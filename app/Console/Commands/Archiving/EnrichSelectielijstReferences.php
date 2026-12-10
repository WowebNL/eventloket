<?php

namespace App\Console\Commands\Archiving;

use App\Models\Archiving\DestructionListItem;
use App\Services\Archiving\SelectielijstLookup;
use App\ValueObjects\Archiving\SelectielijstReference;
use Illuminate\Console\Command;

/**
 * Adds the readable selectielijst reference to destruction list items that
 * were added before it was looked up, or whose lookup failed at the time.
 * That includes items with a resultaat but no procestype: every resultaat in
 * the selectielijst belongs to a procestype, so a missing one means its
 * lookup failed. An item is only updated when the new lookup gives an answer.
 *
 * Only items on lists without a destruction report: a report is a fixed
 * record of what was destroyed, and its items are copied into it when it is
 * written, so changing a list item afterwards would not change the report.
 */
class EnrichSelectielijstReferences extends Command
{
    protected $signature = 'archiving:enrich-selectielijst-references
                            {--dry-run : Report how many items lack a complete reference without looking anything up}';

    protected $description = 'Look up the readable selectielijst reference for destruction list items that do not have a complete one yet';

    public function handle(SelectielijstLookup $lookup): int
    {
        $query = DestructionListItem::query()
            ->whereNotNull('selectielijstklasse')
            ->where(fn ($query) => $query
                ->whereNull('selectielijst_resultaat_nummer')
                ->orWhereNull('selectielijst_procestype_nummer')
                ->orWhereNull('selectielijst_procestype_jaar'))
            ->whereHas('destructionList', fn ($query) => $query->whereNull('destruction_report_id'));

        if ($this->option('dry-run')) {
            $this->info("{$query->count()} item(s) without a complete selectielijst reference.");

            return self::SUCCESS;
        }

        $enriched = 0;
        $missing = 0;

        $query->chunkById(100, function ($items) use ($lookup, &$enriched, &$missing): void {
            /** @var DestructionListItem $item */
            foreach ($items as $item) {
                $reference = $lookup->resolve($item->selectielijstklasse);

                if ($reference === null) {
                    $missing++;

                    continue;
                }

                $item->update(SelectielijstReference::itemAttributes($reference));
                $enriched++;
            }
        });

        $this->info("Enriched {$enriched} item(s); {$missing} item(s) without an answer from the Selectielijst API.");

        return self::SUCCESS;
    }
}
