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
 * Persistence layer for the draft storage of the event form. Wraps the
 * `Draft` Eloquent model so the Filament pages do not handle database
 * records directly. A user can have several drafts per organisation,
 * capped at MAX_DRAFTS; drafts that have not been touched for
 * EXPIRY_MONTHS are pruned.
 */
class DraftStore
{
    public const MAX_DRAFTS = 5;

    public const EXPIRY_MONTHS = 6;

    /** Field key the display name of a draft is derived from. */
    private const NAME_FIELD = 'watIsDeNaamVanHetEvenementVergunning';

    /**
     * All drafts of this user within this organisation, most recently
     * edited first. Expired drafts are pruned first, so the list never
     * shows drafts that are about to disappear.
     *
     * The returned models are loaded with Draft::LIST_COLUMNS and have no
     * `state` attribute: load the state with a separate query (for example
     * findFor()) when it is needed.
     *
     * @return Collection<int, Draft>
     */
    public function listFor(User $user, Organisation $organisation): Collection
    {
        $this->pruneExpired($user, $organisation);

        return Draft::query()
            ->select(Draft::LIST_COLUMNS)
            ->ownedBy($user, $organisation)
            ->orderByDesc('updated_at')
            ->get();
    }

    /**
     * Ownership-scoped lookup: returns null for an unknown id as well as
     * for a draft of another user or organisation, so callers cannot tell
     * the two apart (and nothing leaks).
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
            // Filter in PHP instead of with a JSON query: an empty values
            // bag serialises as `[]` but a filled one as an object, which
            // would break e.g. jsonb_array_length() on Postgres. These are
            // at most MAX_DRAFTS rows, so this is cheap.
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
     * Persist the state and current step, and update the derived display name.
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
     * Cheap update of only the current step (step navigation without a
     * field change does not need to rewrite the whole state JSON).
     */
    public function saveStep(Draft $draft, ?string $currentStepKey): void
    {
        $draft->update(['current_step_key' => $currentStepKey]);
    }

    /**
     * Delete a concept together with the files that were uploaded into it
     * and the map geometries stored for it (see DraftGeometryStore).
     *
     * A file stays when another concept or a zaak of the organisation still
     * holds its path: a submitted concept is deleted right after its zaak was
     * created with the same paths, and a concept copied from an earlier zaak
     * before copies got their own files carries the paths of that zaak.
     * Drafts removed in bulk, such as the expired ones below, are covered by
     * the daily cleanup of orphaned geometries.
     */
    public function delete(Draft $draft): void
    {
        // The rows of the drafts list are loaded without `state` (see
        // Draft::LIST_COLUMNS), and the upload paths are read from it.
        if (! array_key_exists('state', $draft->getAttributes())) {
            $draft->refresh();
        }

        $draft->delete();

        // The upload cleanup never throws, so it runs first and a failure in
        // the geometry cleanup cannot keep the uploads behind.
        $this->deleteUploadsOf($draft, static fn (int $organisationId): array => FormUploadFiles::heldByDrafts($organisationId, $draft->id)
            + FormUploadFiles::heldByZaken($organisationId));

        app(DraftGeometryStore::class)->forgetDraft($draft->id);
    }

    /**
     * Remove drafts that have not been edited for EXPIRY_MONTHS. Without
     * arguments globally (for the scheduled job); with user and organisation
     * scoped to them (defensive cleanup before the list is shown).
     *
     * @return int number of removed drafts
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

        foreach (Draft::lazyWithState($query) as $draft) {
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
