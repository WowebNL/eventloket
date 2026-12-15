<?php

declare(strict_types=1);

namespace App\Console\Commands\Zaak;

use App\Enums\ZaakResyncOutcome;
use App\Models\Zaak;
use App\Services\Zgw\ZaakResync;
use App\ValueObjects\ZGW\ZaakResyncResult;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads zaken again from their own ZGW connection and brings the local
 * reference data in line, see {@see ZaakResync}.
 *
 * The selection is one of three: given zaaknummers, the open (or all) zaken of
 * a connection or municipality, or the zaken stuck on the "being processed"
 * placeholder. Imported zaken and zaken without a ZGW url are never selected.
 *
 * The output names a zaak by its local id, its zaaknummer and its connection.
 * Of the status and the resultaat it shows the old and the new description;
 * of every other field only the name. Eigenschap values never appear, since
 * they can identify people. A failure shows the HTTP status, never a body.
 */
class ResyncZakenFromZgw extends Command
{
    /** How long a zaak has to sit on the placeholder before --stuck picks it up. */
    private const STUCK_AFTER_MINUTES = 60;

    /** Zaaknummers given with --public-id that matched no zaak. */
    private int $notFound = 0;

    protected $signature = 'zaak:resync-zgw
        {--public-id=* : Zaaknummer of a zaak to read again (repeatable); needs --connection when the number exists on more than one connection}
        {--connection= : Only zaken on this ZGW connection}
        {--municipality= : Only zaken of this municipality (id)}
        {--open : With --connection or --municipality: the zaken that are open locally, including those on the placeholder}
        {--all : With --connection or --municipality: all zaken}
        {--stuck : The zaken that have sat on the placeholder for over an hour, on every connection}
        {--dry-run : Only read and show the differences; write nothing, send nothing}
        {--notify-status-change : Send the status change notification to the organiser users when the status changed}
        {--limit= : Read at most this many zaken}';

    protected $description = 'Read zaken again from their ZGW connection and update the local status, resultaat and eigenschappen.';

    public function handle(ZaakResync $resync): int
    {
        $error = $this->validateOptions();

        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $notify = (bool) $this->option('notify-status-change');
        $limit = $this->option('limit') === null ? null : (int) $this->option('limit');

        $zaken = $this->select();

        if ($zaken === null) {
            return self::FAILURE;
        }

        if ($limit !== null) {
            $zaken = $zaken->take($limit);
        }

        if ($dryRun) {
            $this->line('Dry run: nothing is written and nothing is sent.');
        }

        $this->line(sprintf('Selected %d zaak/zaken.', $zaken->count()));

        $tally = ['read' => 0, 'changed' => 0, 'unchanged' => 0, 'failed' => $this->notFound];

        foreach ($zaken as $zaak) {
            $result = $resync->run($zaak, $dryRun, $notify, withCounts: true);
            $this->printResult($result);

            match ($result->outcome) {
                ZaakResyncOutcome::Failed => $tally['failed']++,
                ZaakResyncOutcome::Unchanged => $tally['unchanged']++,
                ZaakResyncOutcome::Updated, ZaakResyncOutcome::WouldUpdate => $tally['changed']++,
            };

            if ($result->outcome !== ZaakResyncOutcome::Failed) {
                $tally['read']++;
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'Read: %d, %s: %d, unchanged: %d, failed: %d.',
            $tally['read'],
            $dryRun ? 'would change' : 'changed',
            $tally['changed'],
            $tally['unchanged'],
            $tally['failed'],
        ));

        return $tally['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function validateOptions(): ?string
    {
        $publicIds = (array) $this->option('public-id');
        $open = (bool) $this->option('open');
        $all = (bool) $this->option('all');
        $stuck = (bool) $this->option('stuck');
        $scoped = $this->option('connection') !== null || $this->option('municipality') !== null;

        if ($open && $all) {
            return 'Pass either --open or --all, not both.';
        }

        $selections = ($publicIds !== [] ? 1 : 0) + ($open || $all ? 1 : 0) + ($stuck ? 1 : 0);

        if ($selections !== 1) {
            return 'Select the zaken with exactly one of --public-id, --open/--all (with --connection or --municipality) or --stuck.';
        }

        if (($open || $all) && ! $scoped) {
            return '--open and --all need --connection or --municipality.';
        }

        $municipality = $this->option('municipality');

        if ($municipality !== null && ! ctype_digit((string) $municipality)) {
            return '--municipality takes the id of a municipality.';
        }

        $limit = $this->option('limit');

        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1)) {
            return '--limit takes a positive number.';
        }

        return null;
    }

    /**
     * The zaken to read, in id order, or null when the selection is refused.
     *
     * The connection of a zaak follows its zaaktype and is not a column, so
     * that filter runs on the models, chunk by chunk.
     *
     * @return Collection<int, Zaak>|null
     */
    private function select(): ?Collection
    {
        $connection = $this->option('connection');
        $municipality = $this->option('municipality');
        $publicIds = array_values(array_unique((array) $this->option('public-id')));

        $query = Zaak::query()
            ->with('zaaktype')
            ->whereNotNull('zgw_zaak_url')
            ->when($municipality !== null, fn (Builder $query) => $query->whereHas(
                'zaaktype',
                fn (Builder $zaaktype) => $zaaktype->where('municipality_id', (int) $municipality),
            ))
            ->when($publicIds !== [], fn (Builder $query) => $query->whereIn('public_id', $publicIds))
            ->when($this->option('stuck'), fn (Builder $query) => $query->where('updated_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES)));

        $selected = collect();

        $query->chunkById(200, function (Collection $zaken) use ($connection, &$selected): void {
            foreach ($zaken as $zaak) {
                /** @var Zaak $zaak */
                if ($connection !== null && $zaak->zgwConnectionName() !== $connection) {
                    continue;
                }

                if ($this->option('open') && ! $this->isOpenLocally($zaak)) {
                    continue;
                }

                if ($this->option('stuck') && ! ZaakResync::isPlaceholder($zaak->reference_data->resultaat)) {
                    continue;
                }

                $selected->push($zaak);
            }
        });

        if ($publicIds === []) {
            return $selected;
        }

        return $this->checkPublicIds($publicIds, $selected);
    }

    private function isOpenLocally(Zaak $zaak): bool
    {
        $resultaat = $zaak->reference_data->resultaat;

        return $resultaat === null || $resultaat === '' || ZaakResync::isPlaceholder($resultaat);
    }

    /**
     * A zaaknummer is only unique per connection. When one matches zaken on
     * more than one connection the command cannot know which is meant, so it
     * refuses the whole run rather than guess.
     *
     * @param  list<string>  $publicIds
     * @param  Collection<int, Zaak>  $selected
     * @return Collection<int, Zaak>|null
     */
    private function checkPublicIds(array $publicIds, Collection $selected): ?Collection
    {
        $byPublicId = $selected->groupBy('public_id');
        $ambiguous = false;

        foreach ($publicIds as $publicId) {
            $matches = $byPublicId->get($publicId, collect());

            if ($matches->isEmpty()) {
                $this->warn(sprintf('%s: no zaak with this zaaknummer%s.', $publicId, $this->option('connection') !== null ? ' on this connection' : ''));
                $this->notFound++;

                continue;
            }

            if ($matches->count() > 1) {
                $ambiguous = true;
                $this->error(sprintf(
                    '%s exists on more than one connection (%s); pass --connection.',
                    $publicId,
                    $matches->map(fn (Zaak $zaak): string => $zaak->zgwConnectionName())->unique()->sort()->implode(', '),
                ));
            }
        }

        return $ambiguous ? null : $selected;
    }

    private function printResult(ZaakResyncResult $result): void
    {
        $this->newLine();
        $this->line(sprintf('%s %s [%s] %s', $result->zaakId, $result->publicId ?? '-', $result->connection, $result->outcome->value));

        if ($result->outcome === ZaakResyncOutcome::Failed) {
            $this->line('  failed: '.$result->failure);

            return;
        }

        foreach (['status_name' => 'status', 'resultaat' => 'resultaat'] as $field => $label) {
            if (isset($result->changes[$field])) {
                $this->line(sprintf('  %s: %s -> %s', $label, $this->show($result->changes[$field]['old']), $this->show($result->changes[$field]['new'])));
            }
        }

        $urlFields = array_values(array_intersect(array_keys($result->changes), ['statustype_url', 'resultaattype_url']));

        if ($urlFields !== []) {
            $this->line('  changed: '.implode(', ', $urlFields));
        }

        if ($result->changedEigenschappen !== []) {
            $this->line('  changed eigenschappen: '.implode(', ', $result->changedEigenschappen));
        }

        $this->line(sprintf(
            '  in ZGW: status %s, resultaat %s, einddatum %s, documents %s, besluiten %s',
            $this->show($result->statusName),
            $this->show($result->resultaat),
            $result->einddatum ?? '(none)',
            $result->documentCount ?? '?',
            $result->besluitCount ?? '?',
        ));

        if ($result->notified > 0) {
            $this->line(sprintf('  status change notification sent to %d user(s)', $result->notified));
        }
    }

    private function show(mixed $value): string
    {
        return $value === null || $value === '' ? '(none)' : '"'.$value.'"';
    }
}
