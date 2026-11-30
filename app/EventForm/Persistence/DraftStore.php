<?php

declare(strict_types=1);

namespace App\EventForm\Persistence;

use App\EventForm\State\FormState;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uploads\FormUploadFiles;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Persistence-laag voor de concept-opslag van het evenementformulier.
 * Wraps de `Draft`-eloquent zodat de Filament-pages niet direct met
 * DB-records rommelen. Een gebruiker kan per organisatie meerdere
 * concepten hebben, gecapt op MAX_DRAFTS; concepten die EXPIRY_MONTHS
 * niet zijn aangeraakt worden opgeruimd.
 */
class DraftStore
{
    public const MAX_DRAFTS = 5;

    public const EXPIRY_MONTHS = 6;

    /** Veld-key waaruit de weergavenaam van een concept wordt afgeleid. */
    private const NAME_FIELD = 'watIsDeNaamVanHetEvenementVergunning';

    /**
     * Alle concepten van deze gebruiker binnen deze organisatie, meest
     * recent bewerkt eerst. Ruimt eerst verlopen concepten op zodat de
     * lijst nooit concepten toont die op het punt van verdwijnen staan.
     *
     * @return Collection<int, Draft>
     */
    public function listFor(User $user, Organisation $organisation): Collection
    {
        $this->pruneExpired($user, $organisation);

        return Draft::query()
            ->ownedBy($user, $organisation)
            ->orderByDesc('updated_at')
            ->get();
    }

    /**
     * Ownership-scoped lookup: geeft null terug bij een onbekend id óf
     * een concept van een andere gebruiker/organisatie, zodat callers
     * geen onderscheid (en dus geen informatie-lek) hebben.
     */
    public function findFor(User $user, Organisation $organisation, int|string $draftId): ?Draft
    {
        if (! is_numeric($draftId)) {
            return null;
        }

        /** @var Draft|null $draft */
        $draft = Draft::query()
            ->ownedBy($user, $organisation)
            ->whereKey((int) $draftId)
            ->first();

        return $draft;
    }

    public function hasCapacity(User $user, Organisation $organisation): bool
    {
        return Draft::query()->ownedBy($user, $organisation)->count() < self::MAX_DRAFTS;
    }

    /**
     * Create a new concept. An existing concept without filled fields is
     * reused so repeated "Start nieuwe aanvraag" clicks do not stack empty
     * junk rows — except when the new state itself is already filled
     * (prefill), in which case a dedicated row is wanted.
     *
     * `$sourceZaakId` records which zaak the concept was prefilled from;
     * callers must only pass an id whose ownership has been verified
     * (PrefillLoader enforces the organisation guard).
     *
     * @throws DraftLimitReached when MAX_DRAFTS has been reached
     */
    public function create(
        User $user,
        Organisation $organisation,
        FormState $state,
        ?string $currentStepKey = null,
        ?string $sourceZaakId = null,
    ): Draft {
        if ($state->fields() === []) {
            // In PHP filteren i.p.v. een JSON-query: een lege values-bag
            // serialiseert als `[]` maar een gevulde als object, waardoor
            // bv. jsonb_array_length() op Postgres zou breken. Het zijn
            // hooguit MAX_DRAFTS rijen, dus dit is goedkoop.
            $existingEmpty = Draft::query()
                ->ownedBy($user, $organisation)
                ->get()
                ->first(fn (Draft $draft): bool => empty($draft->state['values'] ?? []));

            if ($existingEmpty instanceof Draft) {
                return $existingEmpty;
            }
        }

        if (! $this->hasCapacity($user, $organisation)) {
            throw new DraftLimitReached;
        }

        return Draft::create([
            'user_id' => $user->id,
            'organisation_id' => $organisation->id,
            'source_zaak_id' => $sourceZaakId,
            'state' => $state->toSnapshot(),
            'name' => $this->deriveName($state),
            'current_step_key' => $currentStepKey,
        ]);
    }

    /**
     * Persisteer state + huidige stap en werk de afgeleide weergavenaam bij.
     */
    public function save(Draft $draft, FormState $state, ?string $currentStepKey): void
    {
        $draft->update([
            'state' => $state->toSnapshot(),
            'name' => $this->deriveName($state),
            'current_step_key' => $currentStepKey,
        ]);
    }

    /**
     * Goedkope update van alleen de huidige stap (stap-navigatie zonder
     * veldwijziging hoeft niet de hele state-JSON opnieuw te schrijven).
     */
    public function saveStep(Draft $draft, ?string $currentStepKey): void
    {
        $draft->update(['current_step_key' => $currentStepKey]);
    }

    /**
     * Delete a concept together with the files that were uploaded into it.
     *
     * A file stays when another concept or a zaak of the organisation still
     * holds its path: a submitted concept is deleted right after its zaak was
     * created with the same paths, and a concept copied from an earlier zaak
     * before copies got their own files carries the paths of that zaak.
     */
    public function delete(Draft $draft): void
    {
        $draft->delete();

        $this->deleteUploadsOf($draft, static fn (int $organisationId): array => FormUploadFiles::heldByDrafts($organisationId, $draft->id)
            + FormUploadFiles::heldByZaken($organisationId));
    }

    /**
     * Verwijder concepten die EXPIRY_MONTHS niet zijn bewerkt. Zonder
     * argumenten globaal (voor de scheduled job); met user+organisation
     * gescoped (defensieve opruiming vóór het tonen van de lijst).
     *
     * @return int aantal verwijderde concepten
     */
    public function pruneExpired(?User $user = null, ?Organisation $organisation = null): int
    {
        $query = Draft::query()
            ->where('updated_at', '<', now()->subMonths(self::EXPIRY_MONTHS));

        if ($user !== null && $organisation !== null) {
            $query->ownedBy($user, $organisation);
        }

        // One by one instead of a single delete query, so the uploads of each
        // concept go along with it. What the other concepts and the zaken of an
        // organisation hold is read once per organisation for the whole run,
        // and the concepts removed in this run no longer count as holders.
        $holders = [];
        $removed = [];
        $deleted = 0;

        foreach ($query->lazyById(100) as $draft) {
            /** @var Draft $draft */
            $draft->delete();
            $removed[(int) $draft->id] = true;
            $deleted++;

            $this->deleteUploadsOf($draft, function (int $organisationId) use (&$holders, $removed): array {
                $holders[$organisationId] ??= [
                    'drafts' => FormUploadFiles::draftsHolding($organisationId),
                    'zaken' => FormUploadFiles::heldByZaken($organisationId),
                ];

                $held = $holders[$organisationId]['zaken'];
                foreach ($holders[$organisationId]['drafts'] as $path => $draftIds) {
                    if (array_diff_key(array_flip($draftIds), $removed) !== []) {
                        $held[$path] = true;
                    }
                }

                return $held;
            });
        }

        return $deleted;
    }

    /**
     * Remove the uploaded files of a deleted concept that nothing else holds.
     *
     * Only files inside the upload directory of the concept's own organisation
     * are touched: the paths come from stored form state and are not trusted.
     *
     * Best effort: the concept itself is already gone, and a file left behind
     * is cleared up later, so a failure here is reported and never breaks the
     * caller. Submitting an application deletes its concept right after the
     * zaak was created, and the rest of the submission must still run.
     *
     * @param  callable(int): array<string, true>  $heldBy  the paths still held by others in an organisation
     */
    private function deleteUploadsOf(Draft $draft, callable $heldBy): void
    {
        try {
            $paths = array_keys(FormUploadFiles::inValues($draft->state['values'] ?? null));
            if ($paths === []) {
                return;
            }

            $organisation = $draft->organisation;
            $directory = FormUploadFiles::directoryOf($organisation instanceof Organisation ? $organisation : null);
            $paths = array_filter($paths, fn (string $path): bool => FormUploadFiles::isInside($path, $directory));
            if ($paths === []) {
                return;
            }

            $held = $heldBy((int) $draft->organisation_id);

            $disk = Storage::disk('local');
            foreach ($paths as $path) {
                if (! isset($held[$path])) {
                    $disk->delete($path);
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function deriveName(FormState $state): ?string
    {
        $name = $state->get(self::NAME_FIELD);
        if (! is_string($name)) {
            return null;
        }

        $name = trim($name);

        return $name === '' ? null : mb_substr($name, 0, 255);
    }
}
