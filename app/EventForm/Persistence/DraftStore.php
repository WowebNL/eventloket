<?php

declare(strict_types=1);

namespace App\EventForm\Persistence;

use App\EventForm\State\FormState;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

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
     * Remove a draft together with the map geometries stored for it (see
     * DraftGeometryStore). Drafts removed in bulk, such as the expired ones
     * below, are covered by the daily cleanup of orphaned geometries.
     */
    public function delete(Draft $draft): void
    {
        $draft->delete();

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

        return $query->delete();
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
