<?php

declare(strict_types=1);

namespace App\EventForm\Persistence;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps large map geometries of a draft out of the Livewire snapshot.
 *
 * Livewire sends the complete public state of a component to the browser and
 * back on every request, and the event form holds its answers twice in that
 * state (`$data` and the state snapshot). A route read from a GPX file easily
 * has tens of thousands of positions, which takes the request past the size
 * Livewire accepts and makes every following action on the form fail.
 *
 * On the way out (dehydrate) every feature of a map field with more positions
 * than the map lets the organiser edit is written to disk under its draft and
 * replaced by a reference: the sha256 of its geometry plus its number of
 * positions. On the way in (hydrate) the reference is replaced by the stored
 * geometry again. Everything the server does between those two moments
 * (location check, validation, saving the draft, submitting, the case system,
 * the PDF) therefore keeps working on the complete geometry; nothing is
 * simplified. The map fetches a referenced geometry through the form page.
 *
 * A reference is only ever resolved inside the directory of the draft that
 * the page is locked to, and only when it has the exact shape of a sha256, so
 * a reference sent by the browser can never point at another draft or another
 * file. An unknown reference resolves to nothing and its feature is dropped.
 */
final class DraftGeometryStore
{
    /** The map fields of the event form that can hold a large geometry. */
    public const MAP_FIELDS = ['routesOpKaart', 'locatieSOpKaart'];

    /** Directory on the local disk, one subdirectory per draft id. */
    public const DIRECTORY = 'event-form-geometry';

    /** Feature property that carries the reference on the wire. */
    public const REF_PROPERTY = 'wireRef';

    /** Feature property that carries the number of positions on the wire. */
    public const POSITIONS_PROPERTY = 'wirePositions';

    /**
     * How long a stored geometry that the saved draft no longer uses is kept.
     * An open page can still refer to it until its next request, and a page
     * cannot outlive its session, which is far shorter than this.
     */
    public const UNUSED_GRACE_HOURS = 24;

    /**
     * Geometries read or written during this request, keyed on draft and
     * reference, so `$data` and the state snapshot share one decoded copy.
     *
     * @var array<string, array<string, mixed>|null>
     */
    private array $resolved = [];

    /**
     * Replace the large geometries in the map fields of a values array by
     * references, storing each geometry under the draft.
     *
     * With `$persist` off nothing is written, for a page whose draft has just
     * been removed: its last response must not leave files behind.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function toWire(array $values, int $draftId, bool $persist = true): array
    {
        $issued = [];

        foreach (self::MAP_FIELDS as $field) {
            if (isset($values[$field]) && is_array($values[$field])) {
                $values[$field] = $this->mapToWire($values[$field], $draftId, $persist, $issued);
            }
        }

        if ($persist && $issued !== []) {
            $this->keepWithinLimit($draftId, $issued);
        }

        return $values;
    }

    /**
     * Put the stored geometry back for every reference in the map fields of a
     * values array. A reference that does not resolve drops its feature.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function fromWire(array $values, int $draftId): array
    {
        foreach (self::MAP_FIELDS as $field) {
            if (isset($values[$field]) && is_array($values[$field])) {
                $values[$field] = $this->mapFromWire($values[$field], $draftId);
            }
        }

        return $values;
    }

    /**
     * The stored geometry behind a reference of this draft, or null.
     *
     * When the file is missing (cleaned up, or written on another server) but
     * the saved draft still holds a geometry with this reference, that
     * geometry is used and stored again.
     *
     * @return array<string, mixed>|null
     */
    public function load(int $draftId, string $ref): ?array
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $ref) !== 1) {
            return null;
        }

        $key = $draftId.':'.$ref;
        if (array_key_exists($key, $this->resolved)) {
            return $this->resolved[$key];
        }

        $geometry = $this->read($draftId, $ref) ?? $this->recoverFromDraft($draftId, $ref);

        return $this->resolved[$key] = $geometry;
    }

    /** Remove everything stored for a draft. */
    public function forgetDraft(int $draftId): void
    {
        $this->disk()->deleteDirectory(self::directory($draftId));

        foreach (array_keys($this->resolved) as $key) {
            if (str_starts_with($key, $draftId.':')) {
                unset($this->resolved[$key]);
            }
        }
    }

    /**
     * Remove what no draft uses any more: the directory of a draft that no
     * longer exists (drafts are also removed in bulk, without model events),
     * and a geometry the saved draft no longer holds once it is older than
     * the grace period.
     *
     * @return int number of directories and files removed
     */
    public function pruneOrphans(): int
    {
        $disk = $this->disk();
        $removed = 0;

        foreach ($disk->directories(self::DIRECTORY) as $directory) {
            $name = basename($directory);
            if (! ctype_digit($name)) {
                continue;
            }

            $draft = Draft::query()->find((int) $name);
            if (! $draft instanceof Draft) {
                $disk->deleteDirectory($directory);
                $removed++;

                continue;
            }

            $inUse = $this->referencesIn($draft);
            $threshold = now()->subHours(self::UNUSED_GRACE_HOURS)->getTimestamp();

            foreach ($disk->files($directory) as $file) {
                $ref = basename($file, '.json');
                if (isset($inUse[$ref]) || $disk->lastModified($file) >= $threshold) {
                    continue;
                }

                $disk->delete($file);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Number of positions in a geometry, nested parts included.
     *
     * @param  array<string, mixed>  $geometry
     */
    public static function positions(array $geometry): int
    {
        if (($geometry['type'] ?? null) === 'GeometryCollection') {
            $count = 0;
            foreach ((array) ($geometry['geometries'] ?? []) as $part) {
                $count += is_array($part) ? self::positions($part) : 0;
            }

            return $count;
        }

        return self::countPositions($geometry['coordinates'] ?? null);
    }

    /**
     * The reference of a geometry: the sha256 of its JSON with the keys of
     * every object sorted, so the same geometry gives the same reference
     * after a round trip through the database.
     *
     * @param  array<string, mixed>  $geometry
     */
    public static function referenceOf(array $geometry): string
    {
        return hash('sha256', (string) json_encode(self::canonical($geometry)));
    }

    /**
     * @param  array<string, mixed>  $mapState
     * @param  array<string, true>  $issued  references handed out, filled in here
     * @return array<string, mixed>
     */
    private function mapToWire(array $mapState, int $draftId, bool $persist, array &$issued): array
    {
        $features = $mapState['geojson']['features'] ?? null;
        if (! is_array($features)) {
            return $mapState;
        }

        $limit = (int) config('maps.editing.max_points');

        foreach ($features as $index => $feature) {
            $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;
            if (! is_array($geometry)) {
                continue;
            }

            $positions = self::positions($geometry);
            if ($positions <= $limit) {
                continue;
            }

            $ref = self::referenceOf($geometry);
            $issued[$ref] = true;
            if ($persist) {
                $this->store($draftId, $ref, $geometry);
            }

            $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
            $properties[self::REF_PROPERTY] = $ref;
            $properties[self::POSITIONS_PROPERTY] = $positions;

            $features[$index] = [
                'type' => 'Feature',
                'properties' => $properties,
                'geometry' => null,
            ];
        }

        $mapState['geojson']['features'] = $features;

        return $mapState;
    }

    /**
     * @param  array<string, mixed>  $mapState
     * @return array<string, mixed>
     */
    private function mapFromWire(array $mapState, int $draftId): array
    {
        $features = $mapState['geojson']['features'] ?? null;
        if (! is_array($features)) {
            return $mapState;
        }

        $resolved = [];
        $seen = [];
        $changed = false;
        $limit = (int) config('maps.editing.max_references_per_field');

        foreach ($features as $feature) {
            $properties = is_array($feature) && is_array($feature['properties'] ?? null) ? $feature['properties'] : null;
            if ($properties === null || ! array_key_exists(self::REF_PROPERTY, $properties)) {
                $resolved[] = $feature;

                continue;
            }

            $changed = true;
            $ref = $properties[self::REF_PROPERTY];

            // A reference is resolved once per field and only up to the limit:
            // a small request must not be able to make the server copy a large
            // geometry over and over. The server never writes the same
            // geometry twice into one field, so a repeat is dropped.
            if (! is_string($ref) || isset($seen[$ref]) || count($seen) >= $limit) {
                continue;
            }
            $seen[$ref] = true;

            $geometry = $this->load($draftId, $ref);
            if ($geometry === null) {
                continue;
            }

            unset($properties[self::REF_PROPERTY], $properties[self::POSITIONS_PROPERTY]);

            $resolved[] = [
                'type' => 'Feature',
                // GeoJSON wants an object here; an empty array would go out
                // as a JSON list (the GPX import writes an empty object too).
                'properties' => $properties === [] ? new \stdClass : $properties,
                'geometry' => $geometry,
            ];
        }

        if ($changed) {
            $mapState['geojson']['features'] = $resolved;
        }

        return $mapState;
    }

    /**
     * Keep at most `maps.editing.max_stored_geometries_per_draft` stored
     * geometries for a draft. Every request can hand in other geometries, and
     * each one is written to disk, so without a bound a single draft could
     * fill the disk until the daily cleanup runs. Above the limit the oldest
     * files go first; a geometry this response refers to, or that the saved
     * draft holds, is never removed.
     *
     * @param  array<string, true>  $issued
     */
    private function keepWithinLimit(int $draftId, array $issued): void
    {
        $disk = $this->disk();
        $files = $disk->files(self::directory($draftId));
        $limit = (int) config('maps.editing.max_stored_geometries_per_draft');

        if (count($files) <= $limit) {
            return;
        }

        $draft = Draft::query()->find($draftId);
        $keep = $issued + ($draft instanceof Draft ? $this->referencesIn($draft) : []);

        $candidates = [];
        foreach ($files as $file) {
            $ref = basename($file, '.json');
            if (! isset($keep[$ref])) {
                $candidates[$file] = $disk->lastModified($file);
            }
        }
        asort($candidates);

        $excess = count($files) - $limit;
        foreach (array_keys($candidates) as $file) {
            if ($excess-- <= 0) {
                break;
            }

            $disk->delete($file);
            unset($this->resolved[$draftId.':'.basename($file, '.json')]);
        }
    }

    /** @param  array<string, mixed>  $geometry */
    private function store(int $draftId, string $ref, array $geometry): void
    {
        $this->resolved[$draftId.':'.$ref] = $geometry;

        $path = self::path($draftId, $ref);
        if (! $this->disk()->exists($path)) {
            $this->disk()->put($path, (string) json_encode($geometry));
        }
    }

    /** @return array<string, mixed>|null */
    private function read(int $draftId, string $ref): ?array
    {
        $json = $this->disk()->get(self::path($draftId, $ref));
        if (! is_string($json)) {
            return null;
        }

        $geometry = json_decode($json, true);

        return is_array($geometry) ? $geometry : null;
    }

    /** @return array<string, mixed>|null */
    private function recoverFromDraft(int $draftId, string $ref): ?array
    {
        $draft = Draft::query()->find($draftId);
        if (! $draft instanceof Draft) {
            return null;
        }

        $geometry = $this->referencesIn($draft)[$ref] ?? null;
        if ($geometry !== null) {
            $this->disk()->put(self::path($draftId, $ref), (string) json_encode($geometry));
        }

        return $geometry;
    }

    /**
     * The large geometries in the saved state of a draft, keyed on reference.
     *
     * @return array<string, array<string, mixed>>
     */
    private function referencesIn(Draft $draft): array
    {
        $values = is_array($draft->state['values'] ?? null) ? $draft->state['values'] : [];
        $limit = (int) config('maps.editing.max_points');
        $found = [];

        foreach (self::MAP_FIELDS as $field) {
            $features = $values[$field]['geojson']['features'] ?? null;
            if (! is_array($features)) {
                continue;
            }

            foreach ($features as $feature) {
                $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;
                if (is_array($geometry) && self::positions($geometry) > $limit) {
                    $found[self::referenceOf($geometry)] = $geometry;
                }
            }
        }

        return $found;
    }

    private static function countPositions(mixed $coordinates): int
    {
        if (! is_array($coordinates) || $coordinates === []) {
            return 0;
        }

        if (is_numeric($coordinates[0] ?? null)) {
            return 1;
        }

        $count = 0;
        foreach ($coordinates as $part) {
            $count += self::countPositions($part);
        }

        return $count;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    private static function directory(int $draftId): string
    {
        return self::DIRECTORY.'/'.$draftId;
    }

    private static function path(int $draftId, string $ref): string
    {
        return self::directory($draftId).'/'.$ref.'.json';
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
