<?php

namespace App\Workbooks;

use App\Content\ContentPack;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads people's own cetome REDact workbooks back into REDact data, exactly (no AI), with the
 * same mapping that fills the templates (templates/mapping.json). A workbook is recognised by
 * its sheet names (any version close to the templates, older sheet names included); protection
 * does not prevent reading (the XML is read directly), a workbook encrypted with a password to open
 * is refused.
 *
 * People's own identifiers are kept: a key cell "PRJ_ASSET_01", "PRJ_SW_01 - Bootloader" or
 * "PRJ_SW_01 — Bootloader" gives the item the code PRJ_ASSET_01 / PRJ_SW_01 (see identifiers()),
 * so the same item is recognised across sheets and files however its label is written.
 *
 * The result is a plan (plain arrays, kept between the preview and the apply):
 *   files    name, workbook key and label of each file read
 *   fields   version.author_name, version.completion_date (Y-m-d), product.description
 *   scoping  question => bool
 *   items    "list|key" => list, label, code, name, description, attributes, sources
 *   links    relation, from item key, to item key
 *   walks    "requirement|item key" => requirement, item, node, verdict, justification
 *   einfo    item, code (null when the text names none), text, patterns of its column, references
 *            (the E.Info identifiers the workbook prints next to a text that names none)
 *   risks    one entry per threat
 *   matrix   level names per rank, level rank per impact and likelihood
 *   warnings sentences for people
 */
final class WorkbookImport
{
    /** @var array<string, mixed> */
    private array $plan;

    /** @var array<string, string> alias "list|code:XX" / "list|name:..." => item key */
    private array $aliases = [];

    /** @var array<string, array<int, string>> block id => row offset (from the block's first row) => item key */
    private array $rowsOf = [];

    /** @var list<string> E.Info identifiers printed next to the text being read */
    private array $references = [];

    /** @var array<string, array<string, true>> list => stems of people's own identifiers ("prj_asset") */
    private array $stems = [];

    /** @var array<string, array<string, array{yes: list<string>, seen: int}>> item key => option attribute => answers */
    private array $options = [];

    public function __construct(
        private readonly ContentPack $pack,
        private readonly Mapping $mapping,
    ) {
        $this->plan = self::emptyPlan();
    }

    /** @return array<string, mixed> */
    public static function emptyPlan(): array
    {
        return ['files' => [], 'fields' => [], 'scoping' => [], 'items' => [], 'links' => [], 'walks' => [],
            'einfo' => [], 'risks' => [], 'matrix' => [], 'warnings' => []];
    }

    /**
     * Which workbook of the mapping a package is (by its sheet names), or null.
     *
     * @return array<string, mixed>|null
     */
    public function detect(XlsxPackage $package): ?array
    {
        $sheets = array_map([Mapping::class, 'normalise'], $package->sheetNames());
        $best = null;
        $bestCount = 0;
        foreach ($this->mapping->workbooks() as $workbook) {
            $wanted = array_map(fn ($s) => Mapping::normalise((string) $s), (array) ($workbook['detect'] ?? []));
            if ($wanted !== [] && array_diff($wanted, $sheets) === [] && count($wanted) > $bestCount) {
                $best = $workbook;
                $bestCount = count($wanted);
            }
        }
        if ($best !== null) {
            return $best;
        }
        // An older template: the same sheets under close names ("Matrix" for "Risk Matrix", a typo).
        foreach ($this->mapping->workbooks() as $workbook) {
            $wanted = array_map('strval', (array) ($workbook['detect'] ?? []));
            $found = array_filter(array_map(fn (string $s) => $this->sheetName($package, $s, true), $wanted));
            if ($wanted !== [] && count($found) === count($wanted) && count(array_unique($found)) === count($wanted) && count($wanted) > $bestCount) {
                $best = $workbook;
                $bestCount = count($wanted);
            }
        }

        return $best;
    }

    /**
     * Read one file into the plan. Returns the workbook definition, or throws WorkbookException.
     *
     * @return array<string, mixed>
     */
    public function read(string $path, string $name): array
    {
        $package = XlsxPackage::open($path);
        try {
            $workbook = $this->detect($package);
            if (! $workbook) {
                throw WorkbookException::unknown();
            }
            $this->rowsOf = [];
            // People's own identifiers first: a sheet may name the items of a list read after it.
            foreach ((array) ($workbook['blocks'] ?? []) as $block) {
                $sheet = ($block['type'] ?? null) === 'list' && isset($block['key'], $block['list']) && ! isset($block['rows_of'])
                    ? $package->sheet((string) $this->sheetName($package, (string) $block['sheet']))
                    : null;
                if ($sheet) {
                    $first = is_numeric($block['first_row'] ?? null) ? (int) $block['first_row'] : $this->firstRowOf((string) $block['sheet']);
                    $this->identifiers((string) $block['list'], array_map(fn (int $row) => $sheet->text($block['key'].$row), range($first, max($first, (int) $block['last_row']))));
                }
            }
            foreach ((array) ($workbook['blocks'] ?? []) as $block) {
                $sheet = $package->sheet((string) $this->sheetName($package, (string) $block['sheet']));
                if (! $sheet) {
                    continue;
                }
                match ($block['type'] ?? null) {
                    'fields' => $this->fields($sheet, $block),
                    'scoping' => $this->scoping($sheet, $block),
                    'list' => $this->listBlock($sheet, $block),
                    'matrix' => $this->matrix($sheet, $block),
                    'risks' => $this->risks($sheet, $block),
                    'risk_matrix' => $this->riskMatrix($sheet, $block),
                    default => null,
                };
            }
            $this->plan['files'][] = ['name' => $name, 'workbook' => (string) $workbook['key']];
        } finally {
            $package->close();
        }
        $this->finishOptions();

        return $workbook;
    }

    /** @return array<string, mixed> */
    public function plan(): array
    {
        $this->plan['links'] = array_values(array_unique($this->plan['links'], SORT_REGULAR));

        return $this->plan;
    }

    /**
     * The package's sheet for a sheet of the mapping: the same name, else the only sheet with a
     * close name (the same words, one side may have more, a letter may differ in a long word).
     * $strict: null when there is none (detection), else the wanted name as it is.
     */
    private function sheetName(XlsxPackage $package, string $wanted, bool $strict = false): ?string
    {
        foreach ($package->sheetNames() as $name) {
            if (Mapping::normalise($name) === Mapping::normalise($wanted)) {
                return $name;
            }
        }
        $close = array_values(array_filter($package->sheetNames(), fn (string $name) => self::closeNames($name, $wanted)));
        if (count($close) === 1) {
            return $close[0];
        }

        return $strict ? null : $wanted;
    }

    private static function closeNames(string $a, string $b): bool
    {
        $words = fn (string $text) => array_values(array_filter(preg_split('/[^a-z0-9]+/', Mapping::normalise($text)) ?: [], fn ($w) => $w !== ''));
        [$few, $many] = count($words($a)) <= count($words($b)) ? [$words($a), $words($b)] : [$words($b), $words($a)];
        if ($few === []) {
            return false;
        }
        foreach ($few as $word) {
            $hit = false;
            foreach ($many as $other) {
                if ($word === $other || (strlen($word) >= 6 && strlen($other) >= 6 && levenshtein($word, $other) <= 1)) {
                    $hit = true;
                    break;
                }
            }
            if (! $hit) {
                return false;
            }
        }

        return true;
    }

    private function warn(string $text): void
    {
        if (count($this->plan['warnings']) < 200 && ! in_array($text, $this->plan['warnings'], true)) {
            $this->plan['warnings'][] = $text;
        }
    }

    // ---- Blocks --------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $block */
    private function fields(Sheet $sheet, array $block): void
    {
        foreach ((array) $block['cells'] as $ref => $spec) {
            $field = (string) ($spec['field'] ?? '');
            if (! empty($spec['export_only']) || $field === '') {
                continue;
            }
            if (isset($spec['rows'])) {
                $lines = array_filter(array_map(fn ($r) => $sheet->text($r), Sheet::range((string) $spec['rows'])), fn ($t) => $t !== '');
                $text = implode("\n", $lines);
            } else {
                $text = $sheet->text((string) $ref);
            }
            if ($text === '' || preg_match('/^\[.*\]$/s', $text) === 1) {
                continue; // empty, or the template's placeholder "[name of the author]"
            }
            if (($spec['format'] ?? null) === 'date') {
                $text = self::date($sheet->get((string) $ref));
                if ($text === null) {
                    continue;
                }
            }
            $this->plan['fields'][$field] ??= $text;
        }
    }

    /** @param  array<string, mixed>  $block */
    private function scoping(Sheet $sheet, array $block): void
    {
        foreach ((array) $block['cells'] as $ref => $question) {
            if (! is_string($question)) {
                continue; // computed by REDact (e.g. "EN 18031 fully implemented")
            }
            $value = $sheet->get((string) $ref);
            if (is_bool($value)) {
                $this->plan['scoping'][$question] = $value;
            } elseif (is_string($value) && in_array(Mapping::normalise($value), ['true', 'false', 'x', 'yes', 'no'], true)) {
                $this->plan['scoping'][$question] = in_array(Mapping::normalise($value), ['true', 'x', 'yes'], true);
            } elseif (is_float($value)) {
                $this->plan['scoping'][$question] = $value !== 0.0;
            }
        }
    }

    /** @param  array<string, mixed>  $block */
    private function listBlock(Sheet $sheet, array $block): void
    {
        $list = (string) $block['list'];
        if (! isset($this->pack->lists()[$list])) {
            return;
        }
        $first = is_numeric($block['first_row'] ?? null) ? (int) $block['first_row'] : $this->firstRowOf((string) $block['sheet']);
        $last = (int) $block['last_row'];
        $positional = isset($block['rows_of']);
        $sequence = $positional ? $this->positional($block) : [];
        $keys = [];

        for ($row = $first; $row <= $last; $row++) {
            if ($positional) {
                // The row names its item (the templates fill column A from the list): that wins over the
                // position, which mirrors the list's rows, blank ones included.
                $label = $sheet->text(($block['key'] ?? 'A').$row);
                $key = ($label !== '' ? $this->lookup($list, $label) : null) ?? ($sequence[$row - $first] ?? null);
            } else {
                $label = self::nothing($sheet->text($block['key'].$row));
                if ($label !== '' && isset($block['key_when_empty']) && self::nothing($sheet->text($block['key_when_empty'].$row)) !== '') {
                    continue;
                }
                if ($label === '') {
                    // No key on the row, but its texts may start with the item's identifier.
                    $key = $this->namedInRow($sheet, $block, $row, $list);
                } elseif ($this->ignored($label, (array) ($block['ignore_keys'] ?? []))) {
                    continue;
                } else {
                    $key = $this->itemKey($list, $label, ! empty($block['creates']), $block['sheet'].'!'.$block['key'].$row);
                }
            }
            if ($key === null) {
                continue;
            }
            $keys[$row - $first] = $key;
            foreach ((array) ($block['columns'] ?? []) as $col => $spec) {
                if (! empty($spec['export_only'])) {
                    continue;
                }
                $this->column($sheet, (string) $col, $row, $spec, $key, $block);
            }
            foreach ((array) ($block['walks'] ?? []) as $walk) {
                $this->walk($sheet, $row, $walk, $key);
            }
        }
        $this->rowsOf[(string) $block['id']] = $keys;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $block
     */
    private function column(Sheet $sheet, string $col, int $row, array $spec, string $key, array $block): void
    {
        $text = $sheet->text($col.$row);
        $item = &$this->plan['items'][$key];
        if (isset($spec['value'])) {
            if ($text === '') {
                return;
            }
            match ($spec['value']) {
                'description' => $item['description'] = $text,
                'reference' => $item['attributes']['reference'] = $text,
                default => null,
            };

            return;
        }
        if (isset($spec['links'])) {
            if ($text === '' || is_array($spec['links'])) {
                return;
            }
            [$relation, $reverse] = Mapping::relation((string) $spec['links']);
            $definition = $this->pack->relations()[$relation] ?? null;
            if (! $definition) {
                return;
            }
            if (isset($spec['attr'])) {
                return;
            }
            $otherList = (string) ($reverse ? $definition['from'] : $definition['to']);
            foreach (self::labels($text) as $label) {
                $other = $this->itemKey($otherList, $label, false, $sheet->part.'!'.$col.$row);
                if ($other !== null) {
                    $this->plan['links'][] = ['relation' => $relation, 'from' => $reverse ? $other : $key, 'to' => $reverse ? $key : $other];
                }
            }

            return;
        }
        if (isset($spec['attr'])) {
            if ($text === '') {
                return;
            }
            if (! isset($spec['map'])) {
                $item['attributes'][$spec['attr']] = $text;

                return;
            }
            $value = $this->mapping->value($spec['map'], $text);
            if ($value === null) {
                $this->warn(__('import.warnings_list.unknown_value', ['value' => mb_substr($text, 0, 60), 'cell' => $block['sheet'].'!'.$col.$row]));

                return;
            }
            $item['attributes'][$spec['attr']] = $value;

            return;
        }
        if (isset($spec['option'])) {
            $value = $text === '' ? null : $this->mapping->value($spec['map'] ?? 'yes_no', $text);
            if (! is_bool($value)) {
                return; // N/A or empty: not answered
            }
            $option = (string) $spec['option'];
            $this->options[$key][$option] ??= ['yes' => [], 'seen' => 0];
            $this->options[$key][$option]['seen']++;
            if ($value) {
                $this->options[$key][$option]['yes'][] = (string) $spec['is'];
            }

            return;
        }
        if (isset($spec['einfo']) && $text !== '') {
            // The workbooks print, in the cell on the left of a text, the E.Info it documents
            // ("E.Info.X-1.Thing, E.Info.X-2.Thing"): those references place a text that names none.
            $this->references = [];
            $index = Sheet::columnIndex($col);
            if ($index > 1 && preg_match_all('/E\.Info\.[A-Za-z0-9.\-]*[A-Za-z0-9]/', $sheet->text(Sheet::columnLetters($index - 1).$row), $found) > 0) {
                foreach ($found[0] as $reference) {
                    $reference = isset($this->pack->einfo()[$reference]) ? $reference : $this->closeEinfo($reference);
                    if ($reference !== null && ! in_array($reference, $this->references, true)) {
                        $this->references[] = $reference;
                    }
                }
            }
            $this->einfo($text, $key, $spec);
            $this->references = [];
        }
    }

    /** @param  array<string, mixed>  $spec */
    private function einfo(string $text, string $key, array $spec): void
    {
        $patterns = array_values((array) $spec['einfo']);
        if (isset($spec['fallback_links'])) {
            // The list REDact writes when no text was documented: links, not a text.
            [$relation, $reverse] = Mapping::relation((string) $spec['fallback_links']);
            $definition = $this->pack->relations()[$relation] ?? null;
            $otherList = $definition ? (string) ($reverse ? $definition['from'] : $definition['to']) : null;
            $others = $otherList ? $this->knownItems($otherList, $text) : null;
            if ($others !== null) {
                foreach ($others as $other) {
                    $this->plan['links'][] = ['relation' => $relation, 'from' => $reverse ? $other : $key, 'to' => $reverse ? $key : $other];
                }

                return;
            }
        }
        if (! empty($spec['plain'])) {
            $code = 'E.Info.'.str_replace('\\', '', (string) $patterns[0]);
            $this->addEinfo($key, $code, $text, $patterns);

            return;
        }
        // "E.Info.X: text" paragraphs, the identifier also written "[E.Info.X]: text"
        $parts = preg_split('/^\[?((?:[^\n\[\]]*? · )?E\.Info\.[A-Za-z0-9.\-]+)\]?:[ \t]*/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $current = null;
        $head = '';
        foreach ($parts as $part) {
            if (preg_match('/^(?:(.*?) · )?(E\.Info\.[A-Za-z0-9.\-]+)$/', $part, $m) === 1) {
                $current = [$m[1], $m[2]];

                continue;
            }
            if ($current === null) {
                $head .= $part;

                continue;
            }
            [$prefix, $code] = $current;
            $target = $key;
            if ($prefix !== '' && isset($spec['via'])) {
                [$relation, $reverse] = Mapping::relation((string) (is_array($spec['via']) ? end($spec['via']) : $spec['via']));
                $definition = $this->pack->relations()[$relation] ?? null;
                $otherList = $definition ? (string) ($reverse ? $definition['from'] : $definition['to']) : null;
                $target = $otherList ? ($this->itemKey($otherList, $prefix, false, '') ?? $key) : $key;
            }
            $this->addEinfo($target, $code, trim($part), $patterns);
            $current = null;
        }
        if (trim($head) !== '') {
            $this->addEinfo($key, null, trim($head), $patterns);
        }
    }

    /** @param  list<string>  $patterns */
    private function addEinfo(string $key, ?string $code, string $text, array $patterns): void
    {
        if ($text === '') {
            return;
        }
        if ($code !== null && ! isset($this->pack->einfo()[$code])) {
            // An identifier written another way ("E.Info.X-4.Authenticator.Goals" for
            // "E.Info.X-4.AUM.Goals"): the only item of the same requirement that ends the same.
            // Otherwise the text is kept and placed by its column, like a text without identifier.
            $close = $this->closeEinfo($code);
            if ($close === null) {
                $this->warn(__('import.warnings_list.unknown_einfo', ['code' => $code]));
            }
            $code = $close;
        }
        $this->plan['einfo'][$key.'|'.($code ?? 'column:'.md5(implode('|', $patterns)))] = [
            'item' => $key, 'code' => $code, 'text' => mb_substr($text, 0, 20000), 'patterns' => $patterns,
            'references' => $code === null ? $this->references : [],
        ];
    }

    private function closeEinfo(string $code): ?string
    {
        $parts = explode('.', $code);
        if (count($parts) < 4) {
            return null;
        }
        $found = [];
        foreach (array_keys($this->pack->einfo()) as $known) {
            $other = explode('.', (string) $known);
            if (count($other) >= 4 && strcasecmp($other[2], $parts[2]) === 0 && strcasecmp((string) end($other), (string) end($parts)) === 0) {
                $found[] = (string) $known;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /** @param  array<string, mixed>  $walk */
    private function walk(Sheet $sheet, int $row, array $walk, string $key): void
    {
        $requirement = (string) $walk['requirement'];
        $entry = $this->plan['walks'][$requirement.'|'.$key] ?? ['requirement' => $requirement, 'item' => $key, 'node' => null, 'verdict' => null, 'justification' => null];
        if (isset($walk['node'])) {
            $text = $sheet->text($walk['node'].$row);
            if ($text !== '' && Mapping::normalise($text) !== Mapping::normalise($this->mapping->notWalked())) {
                $node = $this->mapping->parseNode($requirement, $text);
                $node === null
                    ? $this->warn(__('import.warnings_list.unknown_node', ['value' => mb_substr($text, 0, 40), 'cell' => $walk['node'].$row]))
                    : $entry['node'] = $node;
            }
        }
        if (isset($walk['verdict'])) {
            $text = $sheet->text($walk['verdict'].$row);
            $verdict = $text === '' ? null : $this->mapping->value('verdict', $text);
            if (is_string($verdict)) {
                $entry['verdict'] = $verdict;
            }
        }
        if (isset($walk['justification'])) {
            $text = $sheet->text($walk['justification'].$row);
            if ($text !== '') {
                $entry['justification'] = mb_substr($text, 0, 20000);
            }
        }
        if ($entry['node'] !== null || $entry['verdict'] !== null || $entry['justification'] !== null) {
            $this->plan['walks'][$requirement.'|'.$key] = $entry;
        }
    }

    /** @param  array<string, mixed>  $block */
    private function matrix(Sheet $sheet, array $block): void
    {
        $rows = $this->rowsOf[(string) $block['rows_of']] ?? [];
        $cols = $this->rowsOf[(string) $block['cols_of']] ?? [];
        [$relation] = Mapping::relation((string) $block['relation']);
        $rowsAreTo = ($block['rows_are'] ?? 'from') === 'to';
        $firstCol = Sheet::columnIndex((string) $block['first_col']);
        foreach ($rows as $r => $rowKey) {
            foreach ($cols as $c => $colKey) {
                $mark = $sheet->text(Sheet::columnLetters($firstCol + $c).((int) $block['first_row'] + $r));
                if ($mark !== '') {
                    $this->plan['links'][] = ['relation' => $relation, 'from' => $rowsAreTo ? $colKey : $rowKey, 'to' => $rowsAreTo ? $rowKey : $colKey];
                }
            }
        }
    }

    /** @param  array<string, mixed>  $block */
    private function risks(Sheet $sheet, array $block): void
    {
        $requirements = array_keys($this->pack->requirements());
        for ($row = (int) $block['first_row']; $row <= (int) $block['last_row']; $row++) {
            $risk = ['stride' => [], 'articles' => [], 'requirements' => []];
            foreach ((array) $block['columns'] as $col => $spec) {
                $value = $sheet->get($col.$row);
                $text = $sheet->text($col.$row);
                switch ($spec['risk'] ?? null) {
                    case 'stride':
                        if ($text !== '') {
                            $risk['stride'][] = (string) $spec['is'];
                        }
                        break;
                    case 'article':
                        if ($value === true || in_array(Mapping::normalise($text), ['true', 'x', 'yes'], true)) {
                            $risk['articles'][] = (string) $spec['is'];
                        }
                        break;
                    case 'impact':
                    case 'likelihood':
                        $risk[$spec['risk']] = is_numeric($text) && (int) $text >= 1 && (int) $text <= 5 ? (int) $text : null;
                        break;
                    case 'remediation':
                        foreach ($requirements as $code) {
                            if (preg_match('/(?<![\w-])'.preg_quote((string) $code, '/').'(?![\w-])/', $text) === 1) {
                                $risk['requirements'][] = (string) $code;
                            }
                        }
                        // REDact writes the requirements as a last "[ACM-1, SUM-1]" line
                        $risk['remediation'] = trim(preg_replace('/(^|\n)\[[A-Z0-9, \-]+\]$/', '', $text) ?? $text);
                        break;
                    default:
                        $risk[$spec['risk']] = $text;
                }
            }
            $threat = trim((string) ($risk['threat'] ?? ''));
            if ($threat === '' || $this->ignored($threat, (array) ($block['ignore_keys'] ?? []))) {
                continue;
            }
            $this->plan['risks'][Mapping::normalise($threat)] = $risk;
        }
    }

    /** @param  array<string, mixed>  $block */
    private function riskMatrix(Sheet $sheet, array $block): void
    {
        $levels = [];
        $rowOfRank = [];
        foreach (array_values((array) $block['levels']) as $i => $ref) {
            $name = $sheet->text((string) $ref);
            if ($name !== '') {
                $levels[$i + 1] = mb_substr($name, 0, 60);
                $rowOfRank[Sheet::split((string) $ref)[1]] = $i + 1;
            }
        }
        if (count($levels) !== count((array) $block['levels'])) {
            return;
        }
        [$originCol, $originRow] = Sheet::split((string) $block['origin']);
        $originIndex = Sheet::columnIndex($originCol);
        $cells = [];
        foreach (array_values((array) $block['impacts']) as $r => $impact) {
            foreach (array_values((array) $block['likelihoods']) as $c => $likelihood) {
                $ref = Sheet::columnLetters($originIndex + $c).($originRow + $r);
                $formula = $sheet->formula($ref);
                $rank = null;
                if ($formula !== null && preg_match('/^\$?[A-Z]+\$?(\d+)$/', trim(ltrim($formula, '=')), $m) === 1) {
                    $rank = $rowOfRank[(int) $m[1]] ?? null;
                } else {
                    $found = array_search(Mapping::normalise($sheet->text($ref)), array_map([Mapping::class, 'normalise'], $levels), true);
                    $rank = $found === false ? null : (int) $found;
                }
                if ($rank !== null) {
                    $cells[(int) $impact][(int) $likelihood] = $rank;
                }
            }
        }
        $this->plan['matrix'] = ['levels' => $levels, 'cells' => $cells];
    }

    // ---- Items ---------------------------------------------------------------------------------

    /**
     * The plan key of an item named in a workbook ("AS-01 · Wi-Fi password", "AS-01" or
     * "Wi-Fi password"), creating the plan entry when $creates. Null when unknown.
     */
    private function itemKey(string $list, string $label, bool $creates, string $source): ?string
    {
        [$code, $name] = $this->splitLabel($list, $label);
        if ($code !== null && $this->otherListPrefix($list, $code)) {
            return null; // "SW-02 · Bootloader" read on a row of interfaces: another block's row
        }
        $codeAlias = $code !== null ? $list.'|code:'.Mapping::normalise($code) : null;
        $nameAlias = $name !== '' ? $list.'|name:'.Mapping::normalise($name) : null;
        $key = ($codeAlias ? ($this->aliases[$codeAlias] ?? null) : null)
            ?? ($nameAlias ? ($this->aliases[$nameAlias] ?? null) : null)
            ?? $this->lookup($list, $label);
        if ($key === null) {
            if (! $creates && (! $this->existsInVersion($list) || $this->inAnotherList($list, $label))) {
                return null; // e.g. the interfaces of a sheet read again as its software rows
            }
            $key = $codeAlias ?? $nameAlias ?? null;
            if ($key === null) {
                return null;
            }
            $this->plan['items'][$key] = [
                'list' => $list, 'label' => mb_substr($label, 0, 250), 'code' => $code, 'name' => mb_substr($name, 0, 200),
                'description' => null, 'attributes' => [], 'sources' => [], 'creates' => $creates,
            ];
        }
        if ($creates) {
            $this->plan['items'][$key]['creates'] = true;
        }
        if ($codeAlias) {
            $this->aliases[$codeAlias] = $key;
            $this->plan['items'][$key]['code'] ??= $code;
        }
        if ($nameAlias) {
            $this->aliases[$nameAlias] = $key;
            if (($this->plan['items'][$key]['name'] ?? '') === '' && Mapping::normalise($name) !== Mapping::normalise((string) $this->plan['items'][$key]['code'])) {
                $this->plan['items'][$key]['name'] = $name;
            }
        }
        if ($source !== '' && count($this->plan['items'][$key]['sources']) < 6) {
            $this->plan['items'][$key]['sources'][] = $source;
        }

        return $key;
    }

    /**
     * The plan key of an item already read, however its label is written here: "PRJ_SW_01",
     * "PRJ_SW_01 - Bootloader", "PRJ_SW_01 — Bootloader (v2)" or its name. Never creates.
     */
    private function lookup(string $list, string $label): ?string
    {
        $label = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
        if ($label === '') {
            return null;
        }
        [$code, $name] = $this->splitLabel($list, $label);
        $token = (string) preg_replace('/[\s:,;(].*$/su', '', $label);

        return ($code !== null ? ($this->aliases[$list.'|code:'.Mapping::normalise($code)] ?? null) : null)
            ?? ($name !== '' ? ($this->aliases[$list.'|name:'.Mapping::normalise($name)] ?? null) : null)
            ?? ($this->aliases[$list.'|code:'.Mapping::normalise($label)] ?? null)
            ?? ($this->aliases[$list.'|name:'.Mapping::normalise($label)] ?? null)
            ?? ($token !== '' && $token !== $label ? ($this->aliases[$list.'|code:'.Mapping::normalise($token)] ?? null) : null);
    }

    private function inAnotherList(string $list, string $label): bool
    {
        foreach (array_keys($this->pack->lists()) as $other) {
            if ($other !== $list && $this->lookup((string) $other, $label) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A row without a key: the item one of its texts starts with ("PRJ_SW_01 — Bootloader: …").
     *
     * @param  array<string, mixed>  $block
     */
    private function namedInRow(Sheet $sheet, array $block, int $row, string $list): ?string
    {
        foreach ((array) ($block['columns'] ?? []) as $col => $spec) {
            if (! isset($spec['einfo'])) {
                continue;
            }
            $line = trim((string) strtok($sheet->text($col.$row), "\n"));
            $key = $line === '' ? null : $this->lookup($list, mb_substr($line, 0, 250));
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    /** A cell that says "nothing here" ("N/A", "None", "Not found", "-") reads as empty. */
    private static function nothing(string $text): string
    {
        return preg_match('/^(?:-+|–|—|n\/?a|none|not found|nothing(?: found)?|no (?:known |public |publicly known )?(?:vulnerabilit(?:y|ies)|cves?)(?: found| identified| known)?)\.?$/iu', trim($text)) === 1 ? '' : $text;
    }

    /**
     * People's own identifiers among the keys of a block: tokens "<stem><separator><number>" that
     * form a series ("PRJ_ASSET_01", "PRJ_ASSET_02", …) or are zero-padded. Their stems are
     * remembered per list, so "PRJ_ASSET_03 - Name" later reads as code and name. A lone
     * "AES-256" or "SHA-256" stays a name; vulnerability identifiers stay references.
     *
     * @param  list<string>  $labels
     */
    private function identifiers(string $list, array $labels): void
    {
        $numbers = [];
        $padded = [];
        foreach ($labels as $label) {
            $parts = self::identifierParts((string) preg_replace('/\s.*$/su', '', trim($label)));
            if ($parts === null) {
                continue;
            }
            [$stem, $number] = $parts;
            $numbers[$stem][(int) $number] = true;
            $padded[$stem] = ($padded[$stem] ?? false) || (strlen($number) > 1 && $number[0] === '0');
        }
        foreach ($numbers as $stem => $seen) {
            $count = count($seen);
            $series = $count >= 2 && (max(array_keys($seen)) - min(array_keys($seen)) + 1) <= 2 * $count + 2;
            if ($series || $padded[$stem]) {
                $this->stems[$list][(string) $stem] = true;
            }
        }
    }

    /** @return array{0: string, 1: string}|null stem (lower case) and number of "PRJ_ASSET_01" */
    private static function identifierParts(string $token): ?array
    {
        if (mb_strlen($token) > 80 || preg_match('/^([A-Za-z][A-Za-z0-9]*(?:[._-][A-Za-z0-9]+)*?)[._-](\d{1,6})[A-Za-z]?$/', $token, $m) !== 1
            || preg_match('/^(?:CVE|GHSA|CWE|CAPEC)\b/i', $token) === 1) {
            return null;
        }

        return [strtolower($m[1]), $m[2]];
    }

    private function isIdentifier(string $list, string $token): bool
    {
        $parts = self::identifierParts($token);

        return $parts !== null && isset($this->stems[$list][$parts[0]]);
    }

    /** Items not created by this block may still be matched to the version at preview time. */
    private function existsInVersion(string $list): bool
    {
        return true;
    }

    /** Does a code carry the prefix of another list ("SW-" read where interfaces are expected)? */
    private function otherListPrefix(string $list, string $code): bool
    {
        $own = (string) ($this->pack->lists()[$list]['code_prefix'] ?? '');
        if ($own !== '' && str_starts_with(strtoupper($code), strtoupper($own))) {
            return false;
        }
        foreach ($this->pack->lists() as $key => $definition) {
            $prefix = (string) ($definition['code_prefix'] ?? '');
            if ($key !== $list && $prefix !== '' && str_starts_with(strtoupper($code), strtoupper($prefix))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Labels of a list cell that all name items already read (e.g. the assets of a
     * cryptographic scheme), as plan keys; null when one of them is not an item.
     *
     * @return list<string>|null
     */
    private function knownItems(string $list, string $text): ?array
    {
        foreach ([self::labels($text), preg_split('/[\s,;]+/u', trim($text)) ?: []] as $labels) {
            $keys = [];
            foreach ($labels as $label) {
                $key = $label === '' ? null : $this->lookup($list, $label);
                if ($key === null) {
                    continue 2; // not a list of items written this way: identifiers separated by spaces?
                }
                $keys[] = $key;
            }
            if ($keys !== []) {
                return $keys;
            }
        }

        return null;
    }

    /** @return array{0: string|null, 1: string} code, name */
    private function splitLabel(string $list, string $label): array
    {
        $prefix = (string) ($this->pack->lists()[$list]['code_prefix'] ?? '');
        $label = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
        // "AS-01 · Name" (REDact's labels), or "<list prefix>NN - Name"
        if (preg_match('/^([A-Z]{1,6}-[A-Z0-9._-]{1,20})\s*·\s*(.+)$/u', $label, $m) === 1
            || ($prefix !== '' && preg_match('/^('.preg_quote($prefix, '/').'[A-Z0-9._-]{1,20})\s*[:\-–—]\s*(.+)$/iu', $label, $m) === 1)) {
            return [strtoupper($m[1]), trim($m[2])];
        }
        if ($prefix !== '' && preg_match('/^'.preg_quote($prefix, '/').'[A-Z0-9._-]{1,20}$/i', $label) === 1) {
            return [strtoupper($label), ''];
        }
        // People's own identifiers, kept as written: "PRJ_SW_01 · Name" (REDact wrote it back),
        // "PRJ_SW_01 - Name", "PRJ_SW_01 — Name", "PRJ_SW_01: Name", or "PRJ_SW_01" alone.
        if (preg_match('/^(\S{1,80}?)(?:\s*[·–—]\s*|\s+-\s+|:\s+)(.+)$/u', $label, $m) === 1 && $this->isIdentifier($list, $m[1])) {
            return [$m[1], trim($m[2])];
        }
        if ($this->isIdentifier($list, $label)) {
            return [$label, ''];
        }

        return [null, $label];
    }

    /**
     * Item keys of a positional block (rows tied to another block's rows), filtered by "where"
     * on the attributes read.
     *
     * @param  array<string, mixed>  $block
     * @return array<int, string> row offset => item key
     */
    private function positional(array $block): array
    {
        $keys = $this->rowsOf[(string) $block['rows_of']] ?? [];
        $where = array_diff_key((array) ($block['where'] ?? []), ['unlinked' => true]);
        if ($where === []) {
            return $keys; // row for row, blank rows of the list included
        }

        return array_values(array_filter($keys, function (string $key) use ($where) {
            foreach ($where as $attribute => $allowed) {
                $value = $this->plan['items'][$key]['attributes'][$attribute] ?? null;
                if (! in_array($value, (array) $allowed, true)) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function firstRowOf(string $sheet): int
    {
        foreach ($this->mapping->workbooks() as $workbook) {
            foreach ((array) $workbook['blocks'] as $block) {
                if (($block['sheet'] ?? null) === $sheet && is_numeric($block['first_row'] ?? null)) {
                    return (int) $block['first_row'];
                }
            }
        }

        return 1;
    }

    private function finishOptions(): void
    {
        foreach ($this->options as $key => $attributes) {
            foreach ($attributes as $attribute => $answers) {
                if ($answers['yes'] !== []) {
                    $this->plan['items'][$key]['attributes'][$attribute] = array_values(array_unique($answers['yes']));
                } elseif ($answers['seen'] > 0) {
                    // Every listed category answered "No": none of them, "other" in REDact.
                    $this->plan['items'][$key]['attributes'][$attribute] = ['other'];
                }
            }
        }
        $this->options = [];
    }

    /** @param  list<string>  $patterns */
    private function ignored(string $text, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (@preg_match('/'.str_replace('/', '\/', (string) $pattern).'/i', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> labels of a list cell: one per line, or comma-separated on one line */
    public static function labels(string $text): array
    {
        $lines = preg_split('/\s*\n\s*/u', trim($text)) ?: [];
        if (count($lines) === 1) {
            $lines = preg_split('/\s*[,;]\s*/u', $lines[0]) ?: [];
        }

        $labels = [];
        foreach ($lines as $line) {
            $line = trim(rtrim(trim($line), ','));
            // "PRJ_ASSET_01–PRJ_ASSET_04": each identifier of the range
            if (preg_match('/^(.*?[._-])(\d{1,6})\s*[-–—]\s*\1(\d{1,6})$/u', $line, $m) === 1 && (int) $m[3] > (int) $m[2] && (int) $m[3] - (int) $m[2] <= 200) {
                foreach (range((int) $m[2], (int) $m[3]) as $n) {
                    $labels[] = $m[1].str_pad((string) $n, strlen($m[2]), '0', STR_PAD_LEFT);
                }

                continue;
            }
            $labels[] = $line;
        }

        return array_values(array_filter($labels, fn ($l) => $l !== '' && mb_strlen($l) <= 250));
    }

    private static function date(string|float|bool|null $value): ?string
    {
        if (is_float($value) && $value > 20000 && $value < 80000) {
            return Carbon::create(1899, 12, 30, 0, 0, 0, 'UTC')?->addDays((int) $value)->toDateString();
        }
        if (is_string($value) && trim($value) !== '') {
            try {
                return Carbon::parse(trim($value))->toDateString();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
