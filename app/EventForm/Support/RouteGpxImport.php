<?php

declare(strict_types=1);

namespace App\EventForm\Support;

use App\EventForm\Persistence\DraftGeometryStore;
use App\Support\Geo\GpxParser;
use Filament\Forms\Components\FileUpload;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Turns an uploaded GPX file into the value of the route map field.
 *
 * The map field's state is a GeoJSON FeatureCollection wrapped in
 * `{lat, lng, geojson}`, and everything that reads the route already reads
 * that state: the map renders it, the municipality check collects its lines,
 * the validation rules on the field weigh it, the draft stores it and the case
 * system hands it on. Writing the parsed GPX there is therefore the whole
 * integration. Drawing by hand stops being necessary because the field is
 * filled, not because a rule was relaxed.
 *
 * The value goes straight onto the route field rather than into a row of
 * something: the route question renders as one map that holds as many lines as
 * the organiser needs (see `LocatiePolygonsPatch`), so a file with several
 * tracks or segments becomes several features in that one collection.
 */
final class RouteGpxImport
{
    /** The form field holding the route geometry. */
    public const ROUTE_FIELD = 'routesOpKaart';

    /** The file upload field the route is read from. */
    public const UPLOAD_FIELD = 'gpxBestandVanDeRoute';

    /** Where the upload field keeps the original names of its stored files. */
    public const UPLOAD_NAMES_FIELD = self::UPLOAD_FIELD.'_namen';

    /**
     * The freshly uploaded file in a file-upload field's state, if any.
     *
     * A resumed draft carries stored paths rather than upload objects; those
     * are files that were already imported when they were uploaded, so they
     * are left alone. Re-importing one would overwrite a route the organiser
     * has edited on the map since. When there are several uploads the last
     * one counts, as that is the one chosen last.
     */
    public static function uploadedFile(mixed $state): ?TemporaryUploadedFile
    {
        if ($state instanceof TemporaryUploadedFile) {
            return $state;
        }

        if (! is_array($state)) {
            return null;
        }

        $uploaded = null;

        foreach ($state as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $uploaded = $file;
            }
        }

        return $uploaded;
    }

    /**
     * Whether a route read from a file has more long lines than the form can
     * carry. A line above the edit cap (`maps.editing.max_points`) travels as
     * a reference to a stored copy, and no more than
     * `maps.editing.max_references_per_field` references are resolved per map
     * field. A file with more such lines is refused at the import rather than
     * losing the rest of its route later without a word.
     *
     * @param  array<string, mixed>  $mapState
     */
    public static function hasTooManyLongLines(array $mapState): bool
    {
        $features = $mapState['geojson']['features'] ?? [];
        $cap = (int) config('maps.editing.max_points');
        $long = 0;

        foreach (is_array($features) ? $features : [] as $feature) {
            $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;
            if (is_array($geometry) && DraftGeometryStore::positions($geometry) > $cap) {
                $long++;
            }
        }

        return $long > self::maxLongLines();
    }

    /** The most lines above the edit cap that one file may hold. */
    public static function maxLongLines(): int
    {
        return (int) config('maps.editing.max_references_per_field');
    }

    /**
     * Take a refused upload out of the field and delete it. The files that
     * were there before stay as they were.
     */
    public static function dropUpload(FileUpload $component, TemporaryUploadedFile $file): void
    {
        $files = self::filesIn($component->getRawState());

        foreach ($files as $key => $entry) {
            if ($entry instanceof TemporaryUploadedFile && $entry->getFilename() === $file->getFilename()) {
                unset($files[$key]);
            }
        }

        $file->delete();
        $component->rawState($files);
    }

    /**
     * Leave only the file chosen last in the upload field.
     *
     * The field accepts more than one file in the browser on purpose. With a
     * single file, the upload widget removes the previous file on the server
     * while the new one is still being read, and the state update of that
     * removal makes the widget drop the new file again. Accepting more files
     * avoids that removal altogether; this then keeps the newest upload, so a
     * second file replaces the first one, as the organiser intends.
     *
     * Earlier temporary uploads are deleted. A stored file of a resumed draft
     * only leaves the state, the same as when the organiser removes it.
     *
     * @return array<array-key, mixed> The state of the field afterwards.
     */
    public static function keepNewestUpload(FileUpload $component): array
    {
        $files = self::filesIn($component->getRawState());

        $newest = null;

        foreach ($files as $key => $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $newest = $key;
            }
        }

        if ($newest === null || count($files) < 2) {
            return $files;
        }

        foreach ($files as $key => $file) {
            if ($key !== $newest && $file instanceof TemporaryUploadedFile) {
                $file->delete();
            }
        }

        $files = [$newest => $files[$newest]];
        $component->rawState($files);

        return $files;
    }

    /**
     * The original names of the stored files in the field, keyed by path.
     *
     * A field holding several files keeps its names as a map. A draft saved
     * while the field held one file has a single name instead; that becomes
     * the name of its one stored path, so the original name still reaches the
     * case when the draft is submitted. Names of files no longer in the field
     * are left out.
     *
     * @return array<string, string>
     */
    public static function storedNames(mixed $state, mixed $names): array
    {
        $paths = array_values(array_filter(
            self::filesIn($state),
            fn (mixed $file): bool => is_string($file) && $file !== '',
        ));

        if (is_string($names) && $names !== '') {
            return count($paths) === 1 ? [$paths[0] => $names] : [];
        }

        if (! is_array($names)) {
            return [];
        }

        $kept = [];

        foreach ($paths as $path) {
            if (is_string($names[$path] ?? null)) {
                $kept[$path] = $names[$path];
            }
        }

        return $kept;
    }

    /** @return array<array-key, mixed> */
    private static function filesIn(mixed $state): array
    {
        if (is_array($state)) {
            return $state;
        }

        return $state === null || $state === '' ? [] : [$state];
    }

    /**
     * Read a GPX file into the state of a route map field.
     *
     * @return array<string, mixed>|null `{lat, lng, geojson}`, or null when the
     *                                   file holds no usable route.
     */
    public static function mapStateFrom(TemporaryUploadedFile $file): ?array
    {
        $collection = GpxParser::fromUploadedFile($file);

        if ($collection === null) {
            return null;
        }

        $centre = self::centreOf($collection);

        if ($centre === null) {
            return null;
        }

        return [
            'lat' => $centre[1],
            'lng' => $centre[0],
            'geojson' => $collection,
        ];
    }

    /**
     * Centre of the collection's bounding box, so the map opens on the route.
     *
     * @param  array<string, mixed>  $collection
     * @return array{0: float, 1: float}|null Longitude, latitude.
     */
    private static function centreOf(array $collection): ?array
    {
        $features = $collection['features'] ?? null;

        if (! is_array($features)) {
            return null;
        }

        $minX = $minY = INF;
        $maxX = $maxY = -INF;

        foreach ($features as $feature) {
            if (! is_array($feature)) {
                continue;
            }

            $geometry = $feature['geometry'] ?? null;

            if (! is_array($geometry)) {
                continue;
            }

            $coordinates = $geometry['coordinates'] ?? null;

            if (! is_array($coordinates)) {
                continue;
            }

            foreach ($coordinates as $position) {
                if (! is_array($position) || ! is_numeric($position[0] ?? null) || ! is_numeric($position[1] ?? null)) {
                    continue;
                }

                $x = (float) $position[0];
                $y = (float) $position[1];

                $minX = min($minX, $x);
                $maxX = max($maxX, $x);
                $minY = min($minY, $y);
                $maxY = max($maxY, $y);
            }
        }

        if ($minX === INF) {
            return null;
        }

        return [($minX + $maxX) / 2, ($minY + $maxY) / 2];
    }
}
