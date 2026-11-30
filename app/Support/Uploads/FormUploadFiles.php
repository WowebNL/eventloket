<?php

declare(strict_types=1);

namespace App\Support\Uploads;

use App\EventForm\Persistence\Draft;
use App\EventForm\Schema\FileUploadFields;
use App\Models\Organisation;
use App\Models\Zaak;

/**
 * The files an organiser attached through the file upload fields of the event
 * form, as they are kept on the local disk until they reach the Documenten API.
 *
 * The form stores each file under the upload directory of the organisation
 * (`event-form-uploads/{organisation uuid}/`) and keeps the stored path in the
 * form state, with the original file name next to it in `{key}_namen`. A draft
 * holds that state while it is being filled in, a zaak holds a copy of it in
 * its form_state_snapshot after submitting. The same path can be held by more
 * than one of them: a draft copied from an earlier zaak carries the paths of
 * that zaak, and a deelzaak gets a copy of the snapshot of its hoofdzaak.
 */
final class FormUploadFiles
{
    public const DIRECTORY = 'event-form-uploads';

    /**
     * The stored paths in a values bag of the form state, each with the
     * original file name of the upload.
     *
     * - single field:   values["{key}"] = 'path', values["{key}_namen"] = 'Plan A.pdf'
     * - multiple field: values["{key}"] = [path, …], values["{key}_namen"] = {path: 'Bijlage.pdf', …}
     *
     * Without a stored name (older snapshots) the base name of the path is used.
     *
     * @return array<string, string> path => original file name
     */
    public static function inValues(mixed $values): array
    {
        if (! is_array($values) || $values === []) {
            return [];
        }

        $paths = [];
        foreach (FileUploadFields::keys() as $key) {
            $value = $values[$key] ?? null;
            $names = $values["{$key}_namen"] ?? null;

            if (is_string($value) && $value !== '') {
                $paths[$value] = is_string($names) && $names !== '' ? $names : basename($value);

                continue;
            }

            if (is_array($value)) {
                foreach ($value as $entry) {
                    if (is_string($entry) && $entry !== '') {
                        $paths[$entry] = is_array($names) && isset($names[$entry]) && is_string($names[$entry])
                            ? $names[$entry]
                            : basename($entry);
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * The upload directory of an organisation, with a trailing slash.
     */
    public static function directoryOf(?Organisation $organisation): ?string
    {
        if ($organisation === null || (string) $organisation->uuid === '') {
            return null;
        }

        return sprintf('%s/%s/', self::DIRECTORY, $organisation->uuid);
    }

    /**
     * Whether a path lies inside the given upload directory.
     *
     * The paths come from form state that is stored without file upload
     * validation, so they are not trusted: a path outside the directory, or one
     * that climbs out of it, is never treated as one of its files.
     */
    public static function isInside(string $path, ?string $directory): bool
    {
        return $directory !== null
            && ! str_contains($path, '..')
            && str_starts_with($path, $directory)
            && strlen($path) > strlen($directory);
    }

    /**
     * The paths held by the drafts of an organisation.
     *
     * @return array<string, true>
     */
    public static function heldByDrafts(int $organisationId, ?int $exceptDraftId = null): array
    {
        $held = [];

        $drafts = Draft::query()
            ->where('organisation_id', $organisationId)
            ->when($exceptDraftId !== null, fn ($query) => $query->whereKeyNot($exceptDraftId))
            ->select(['id', 'state']);

        foreach ($drafts->lazyById(100) as $draft) {
            foreach (array_keys(self::inValues($draft->state['values'] ?? null)) as $path) {
                $held[$path] = true;
            }
        }

        return $held;
    }

    /**
     * The paths held by the zaken of an organisation, soft-deleted zaken included.
     *
     * @param  array<int, string>  $exceptZaakIds
     * @return array<string, true>
     */
    public static function heldByZaken(int $organisationId, array $exceptZaakIds = []): array
    {
        $held = [];

        $zaken = Zaak::withTrashed()
            ->where('organisation_id', $organisationId)
            ->whereNotNull('form_state_snapshot')
            ->when($exceptZaakIds !== [], fn ($query) => $query->whereNotIn('id', $exceptZaakIds))
            ->select(['id', 'form_state_snapshot']);

        foreach ($zaken->lazyById(100) as $zaak) {
            foreach (array_keys(self::inValues($zaak->form_state_snapshot['values'] ?? null)) as $path) {
                $held[$path] = true;
            }
        }

        return $held;
    }
}
