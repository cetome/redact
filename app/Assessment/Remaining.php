<?php

namespace App\Assessment;

use App\Declaration\DeclarationData;
use App\Enums\Verdict;
use App\Enums\VersionStatus;
use App\Models\InventoryItem;
use App\Models\RiskEntry;
use App\Support\Links;
use App\Support\WorkflowSummary;

/**
 * Everything still to complete on one product version, in one list (owner 2026-12-08: "a summary
 * of ALL things missing that I need to complete"): one group per workflow step (decision trees and
 * E.Info: one per standard), each row naming what is missing and leading to the place to fix it.
 *
 * Nothing is decided here: every row comes from what the steps already compute (Assessment,
 * ArticlesCheck, InventoryGuide, Justification, AssessmentCases, Conformity, DeclarationData).
 * "later" groups (review, declaration) wait for the rest: listed, not in the count.
 */
final class Remaining
{
    /** Names listed in one row before "+N". */
    private const NAMES = 6;

    /**
     * @var list<array{key: string, anchor: string, label: string, icon: string, href: string, count: int, later: bool,
     *     rows: list<array{label: string, detail: string, href: string, status: string|null, count: int}>}>|null
     */
    private ?array $groups = null;

    public function __construct(private readonly Assessment $assessment) {}

    /** One per version and request, on the Assessment the sidebar already built. */
    public static function for(Assessment $assessment): self
    {
        $attributes = request()->attributes;
        $key = 'redact.remaining.'.$assessment->version->id;
        if (! $attributes->has($key)) {
            $attributes->set($key, new self($assessment));
        }

        return $attributes->get($key);
    }

    /** What is left to do now (the groups that wait for the rest are not counted). */
    public function count(): int
    {
        return array_sum(array_map(fn (array $group) => $group['later'] ? 0 : $group['count'], $this->groups()));
    }

    /**
     * The groups that have something left, in workflow order.
     *
     * @return list<array{key: string, anchor: string, label: string, icon: string, href: string, count: int, later: bool,
     *     rows: list<array{label: string, detail: string, href: string, status: string|null, count: int}>}>
     */
    public function groups(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }
        $a = $this->assessment;
        $groups = [];
        $add = function (string $key, array $rows, ?string $standard = null, bool $later = false) use (&$groups, $a) {
            if ($rows === []) {
                return;
            }
            $groups[] = [
                'key' => $key,
                'anchor' => 'todo-'.$key.($standard !== null ? '-'.$standard : ''),
                'label' => __('workflow.steps.'.$key).($standard !== null ? ' · '.$a->pack->standardName($standard) : ''),
                'icon' => WorkflowSummary::icon($key),
                'href' => $a->stepUrl($key, $standard),
                'count' => array_sum(array_column($rows, 'count')),
                'later' => $later,
                'rows' => $rows,
            ];
        };

        $add('description', $this->description());
        $add('scoping', $this->scoping());
        $add('risks', $this->risks());
        $add('inventory', $this->inventory());
        $add('changes', $this->changes());
        foreach ($a->workingStandards() as $standard) {
            $add('evaluate', $this->evaluations($standard), $standard);
        }
        foreach ($a->workingStandards() as $standard) {
            $add('einfo', $this->einfo($standard), $standard);
        }
        $add('units', $this->units());
        $add('conformity', $this->conformity());
        $add('review', $this->review(), null, true);
        $add('declaration', $this->declaration(), null, true);

        return $this->groups = $groups;
    }

    /** @return array{label: string, detail: string, href: string, status: string|null, count: int} */
    private static function row(string $label, string $detail, string $href, ?string $status = null, int $count = 1): array
    {
        return ['label' => $label, 'detail' => $detail, 'href' => $href, 'status' => $status, 'count' => $count];
    }

    /**
     * "A, B, C (+4)".
     *
     * @param  list<string>  $names
     */
    private static function names(array $names, int $max = self::NAMES): string
    {
        return implode(', ', array_slice($names, 0, $max)).(count($names) > $max ? ' (+'.(count($names) - $max).')' : '');
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function description(): array
    {
        $version = $this->assessment->version;
        $href = $this->assessment->stepUrl('description');
        $rows = [];
        if (blank($version->product->description)) {
            $rows[] = self::row(__('todo.description.text'), __('todo.description.text_detail'), $href);
        }
        if (! $version->product->models()->exists() && ! $version->identifiers()->exists()) {
            $rows[] = self::row(__('todo.description.identifier'), __('todo.description.identifier_detail'), $href);
        }

        return $rows;
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function scoping(): array
    {
        $state = (new ArticlesCheck($this->assessment))->state();

        return $state === 'confirmed' ? [] : [
            self::row(__('todo.scoping.'.$state), __('todo.scoping.'.$state.'_detail'), $this->assessment->stepUrl('scoping')),
        ];
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function risks(): array
    {
        $version = $this->assessment->version;
        $articles = new ArticlesCheck($this->assessment);
        // Same order and numbers as the risk page (ArticlesCheck::risks), with the fields a complete risk needs.
        $risks = $version->riskEntries()->get(['id', 'position', 'threat', 'impact', 'likelihood', 'articles', 'remediation', 'residual_rank'])->values();
        $rows = [];
        if ($risks->isEmpty()) {
            $rows[] = self::row(__('todo.risks.none'), __('todo.risks.none_detail'), $this->assessment->stepUrl('risks'));
        }
        foreach ($risks->values() as $i => $risk) {
            /** @var RiskEntry $risk */
            $missing = array_keys(array_filter([
                'impact' => ! $risk->impact,
                'likelihood' => ! $risk->likelihood,
                'articles' => (array) $risk->articles === [],
                'remediation' => blank($risk->remediation),
                'residual' => $risk->residual_rank === null,
            ]));
            if ($missing !== []) {
                $rows[] = self::row(
                    __('todo.risks.risk', ['n' => $i + 1]).(filled($risk->threat) ? ' · '.$risk->threat : ''),
                    __('todo.missing').' '.implode(', ', array_map(fn (string $field) => __('todo.risks.fields.'.$field), $missing)),
                    route('versions.risks.edit', [$version, $risk->id]),
                );
            }
        }
        foreach ($articles->mismatches() as $mismatch) {
            $rows[] = self::row(
                $mismatch['name'],
                __('todo.risks.'.$mismatch['issue']),
                $this->assessment->stepUrl($mismatch['issue'] === 'no_risk' ? 'risks' : 'scoping'),
            );
        }

        return $rows;
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function inventory(): array
    {
        $rows = [];
        foreach ($this->assessment->inventoryGuide()->steps() as $step) {
            if (! $step['done']) {
                $rows[] = self::row($step['label'], __('todo.inventory.empty'), $step['href']);
            }
        }

        return $rows;
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function changes(): array
    {
        $changes = $this->assessment->changes();
        if ($changes === null || $changes->settled()) {
            return [];
        }

        // What a decision puts back to re-check is listed with the decision trees and the E.Info.
        return [self::row(
            __('todo.changes.decide', ['label' => $changes->previous->label]),
            __('todo.changes.decide_detail'),
            $this->assessment->stepUrl('changes'),
        )];
    }

    /**
     * Decision trees of one standard: one row per walk that needs attention (incomplete, verdict
     * off the path, not justified with the reasons, inconclusive, to re-check), then one row per
     * requirement for the walks not started, then the objects to link first.
     *
     * @return list<array{label: string, detail: string, href: string, status: string|null, count: int}>
     */
    private function evaluations(string $standard): array
    {
        $a = $this->assessment;
        $version = $a->version;
        $rows = [];
        $unlinked = [];
        foreach (array_keys($a->pack->requirementsFor($standard)) as $code) {
            foreach ($a->followsFrom($standard, (string) $code) as $entry) {
                if ($entry['state'] !== 'fail') {
                    $unlinked[$entry['requirement'].'|'.($entry['item']->id ?? '-')] = $entry;
                }
            }
        }
        foreach ($a->applicableRequirements($standard) as $code => $requirement) {
            $code = (string) $code;
            $tree = $a->pack->tree($standard, $code);
            $notStarted = [];
            foreach ($a->targets($standard, $code) as $item) {
                $evaluation = $a->evaluation($standard, $code, $item);
                $status = $a->status($evaluation, $tree);
                if ($status === 'done') {
                    continue;
                }
                $name = $item?->label() ?? __('evaluations.product');
                if ($status === 'missing') {
                    $notStarted[] = $name;

                    continue;
                }
                $detail = match ($status) {
                    'unjustified', 'inconclusive' => $evaluation ? implode(' ', $a->justification()->check($evaluation)->reasons) : '',
                    default => __('todo.evaluate.'.$status),
                };
                $rows[] = self::row($code.' · '.$name, $detail, Links::walk($version, $standard, $code, $item), $status);
            }
            if ($notStarted !== []) {
                $rows[] = self::row(
                    $code.' · '.trans_choice('todo.evaluate.not_started', count($notStarted), ['count' => count($notStarted)]),
                    self::names($notStarted),
                    route('versions.evaluate.requirement', [$version, $standard, $code]),
                    'missing',
                    count($notStarted),
                );
            }
        }
        foreach ($unlinked as $entry) {
            /** @var InventoryItem|null $item */
            $item = $entry['item'];
            $rows[] = self::row(
                $entry['requirement'].' · '.($item?->label() ?? __('evaluations.product')),
                __('todo.evaluate.unlinked'),
                $item ? Links::item($version, $item) : $a->stepUrl('inventory'),
            );
        }

        return $rows;
    }

    /**
     * E.Info of one standard: one row per object, with the identifiers still to write.
     *
     * @return list<array{label: string, detail: string, href: string, status: string|null, count: int}>
     */
    private function einfo(string $standard): array
    {
        $a = $this->assessment;
        $entries = $a->version->einfoEntries()->whereNotNull('text')->where('text', '!=', '')->get(['einfo', 'inventory_item_id', 'recheck']);
        $written = [];
        $recheck = [];
        foreach ($entries as $entry) {
            $key = $entry->einfo.'|'.($entry->inventory_item_id ?? '-');
            $entry->recheck ? $recheck[$key] = true : $written[$key] = true;
        }

        $rows = [];
        foreach ($a->requiredEinfo($standard) as $row) {
            $id = $row['item']->id ?? '-';
            $missing = array_values(array_filter($row['codes'], fn (string $code) => ! isset($written[$code.'|'.$id])));
            if ($missing === []) {
                continue;
            }
            $again = count(array_filter($missing, fn (string $code) => isset($recheck[$code.'|'.$id])));
            $rows[] = self::row(
                $row['item']?->label() ?? __('evaluations.product'),
                self::names($missing, 4),
                Links::einfo($a->version, $standard, $row['item'], true),
                $again === count($missing) ? 'recheck' : null,
                count($missing),
            );
        }

        return $rows;
    }

    /**
     * Assessment units: one row per requirement with the units still to provide, one per unit
     * recorded INCONCLUSIVE. None when they are performed outside REDact.
     *
     * @return list<array{label: string, detail: string, href: string, status: string|null, count: int}>
     */
    private function units(): array
    {
        $cases = AssessmentCases::for($this->assessment);
        if ($cases->external()) {
            return [];
        }
        $base = route('versions.units', $this->assessment->version);
        $missing = [];
        $rows = [];
        foreach ($cases->units() as $unit) {
            $anchor = $base.'#'.AssessmentCases::anchor($unit['standard'], $unit['requirement'], $unit['case']);
            if ($unit['result'] === null) {
                $missing[$unit['standard'].'|'.$unit['requirement']] ??= ['requirement' => $unit['requirement'], 'href' => $anchor, 'cases' => []];
                $missing[$unit['standard'].'|'.$unit['requirement']]['cases'][] = AssessmentCases::label($unit['case']);
            } elseif ($unit['result']->verdict === Verdict::Inconclusive) {
                $rows[] = self::row($unit['requirement'].' · '.AssessmentCases::label($unit['case']), __('todo.units.inconclusive'), $anchor, 'inconclusive');
            }
        }
        $toProvide = [];
        foreach ($missing as $entry) {
            $toProvide[] = self::row($entry['requirement'], self::names($entry['cases']), $entry['href'], null, count($entry['cases']));
        }

        return [...$rows, ...$toProvide];
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function conformity(): array
    {
        $href = $this->assessment->stepUrl('conformity');
        if ($this->assessment->version->conformity_route === null) {
            return [self::row(__('todo.conformity.route'), __('todo.conformity.route_detail'), $href)];
        }

        return $this->assessment->conformity()->conflict()
            ? [self::row(__('todo.conformity.conflict'), __('conformity.conflict'), $href)]
            : [];
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function review(): array
    {
        $status = $this->assessment->version->status;
        if ($status === VersionStatus::Approved) {
            return [];
        }

        return [self::row(
            __('todo.review.'.($status === VersionStatus::InReview ? 'approve' : 'submit')),
            __('todo.review.'.($status === VersionStatus::InReview ? 'approve_detail' : 'submit_detail')),
            $this->assessment->stepUrl('review'),
        )];
    }

    /** @return list<array{label: string, detail: string, href: string, status: string|null, count: int}> */
    private function declaration(): array
    {
        $declaration = new DeclarationData($this->assessment);
        $href = $this->assessment->stepUrl('declaration');
        $rows = [];
        foreach ($declaration->missing() as $field) {
            $rows[] = self::row(__('todo.declaration.'.$field), __('todo.declaration.field_detail'), $href);
        }
        foreach ($declaration->openItems() as $item) {
            if ($item['key'] === 'certificate') {
                $rows[] = self::row($item['label'], __('todo.declaration.certificate_detail'), (string) $item['href']);
            }
        }

        return $rows;
    }
}
