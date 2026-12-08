<?php

namespace App\Assessment;

use App\Ai\Provenance;
use App\Ai\Targets;
use App\Enums\Origin;
use App\Models\EinfoEntry;
use App\Models\ProductVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Save all the pre-filled texts" (owner 2026-12-08): every E.Info field that is still empty and
 * that the inventory can fill (App\Assessment\EinfoPrefill) is saved with the inventory's text,
 * marked "From inventory", for every standard in scope (or one). A text someone wrote,
 * imported or already saved is never touched. Used by the E.Info page's button and after an
 * import, so that what REDact shows as filled in also counts as documented.
 */
final class AcceptPrefill
{
    public function __construct(private readonly Provenance $provenance) {}

    /** How many texts wait to be saved, in one standard or in every standard in scope. */
    public function pending(ProductVersion $version, ?string $standard = null): int
    {
        return $this->run($version, null, $standard);
    }

    /** @return int the number of texts saved */
    public function __invoke(ProductVersion $version, User $by, ?string $standard = null): int
    {
        return $this->run($version, $by, $standard);
    }

    /** $by null: count only. */
    private function run(ProductVersion $version, ?User $by, ?string $standard): int
    {
        $assessment = Assessment::for($version->fresh() ?? $version);
        $prefill = new EinfoPrefill($assessment->pack, $assessment->context());
        $standards = $standard !== null ? [$standard] : $assessment->standards();
        $saved = 0;

        DB::transaction(function () use ($assessment, $prefill, $standards, $version, $by, &$saved) {
            $filled = [];
            foreach ($version->einfoEntries()->get(['einfo', 'inventory_item_id', 'text']) as $entry) {
                if (filled($entry->text)) {
                    $filled[$entry->einfo.'|'.($entry->inventory_item_id ?? '-')] = true;
                }
            }
            foreach ($standards as $code) {
                foreach ($assessment->requiredEinfo($code) as $row) {
                    $item = $row['item'];
                    foreach ([...$row['codes'], ...$row['conditional']] as $einfo) {
                        $key = $einfo.'|'.($item->id ?? '-');
                        $text = isset($filled[$key]) ? null : $prefill->text((string) $einfo, $item);
                        if ($text === null || trim($text) === '') {
                            continue;
                        }
                        $filled[$key] = true;
                        $saved++;
                        if ($by === null) {
                            continue;
                        }
                        EinfoEntry::query()->updateOrCreate(
                            ['product_version_id' => $version->id, 'einfo' => $einfo, 'inventory_item_id' => $item?->id],
                            ['text' => $text, 'updated_by' => $by->id],
                        );
                        $this->provenance->mark('einfo_entry', Targets::einfoKey((string) $einfo, $item?->id), 'text', Origin::FromInventory, $text, null, $by);
                    }
                }
            }
        });

        return $saved;
    }
}
