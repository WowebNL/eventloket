<?php

declare(strict_types=1);

namespace App\Jobs\Zaak;

use App\Actions\Geospatial\CheckIntersects;
use App\Enums\ZaaktypeRole;
use App\EventForm\State\FormState;
use App\EventForm\Submit\EventLocationGeometryBuilder;
use App\EventForm\Submit\MapFormStateToReferenceData;
use App\EventForm\Submit\ZaakeigenschappenMap;
use App\EventForm\Support\Tussenstops;
use App\Exceptions\DoorkomstDeelzaakIncompleteException;
use App\Exceptions\DoorkomstZaakeigenschapRejectedException;
use App\Exceptions\DoorkomstZakenIncompleteException;
use App\Exceptions\ZaaktypeConnectionMismatchException;
use App\Models\Municipality;
use App\Models\MunicipalityZaaktypeMapping;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Observers\ZaakObserver;
use App\Services\Zgw\InitiatorRolBuilder;
use App\Services\Zgw\ZaakReadModel;
use App\Services\Zgw\ZaaktypeBlueprint;
use App\Services\Zgw\ZgwConnectionConfig;
use App\Services\Zgw\ZgwConnectionResolver;
use App\Services\Zgw\ZgwResource;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Brick\Geo\Curve;
use Brick\Geo\Engine\PdoEngine;
use Brick\Geo\Geometry;
use Brick\Geo\GeometryCollection;
use Brick\Geo\Point;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use Woweb\Zgw\Connection\ZgwConnection;
use Woweb\Zgw\Data\Generated\Catalogi\EigenschapData;
use Woweb\Zgw\Exceptions\ApiRequestException;
use Woweb\Zgw\Exceptions\ValidationException;
use Woweb\Zgw\Facades\Zgw;

/**
 * For route events (a zaaktype with `triggers_route_check = true`): creates
 * a "doorkomst" deelzaak for every municipality a route passes through
 * (excluding the start and end municipality) and copies the relevant
 * eigenschappen / initiator / documents / initial status.
 *
 * Input is a `Zaak`; the routes come from `form_state_snapshot` via
 * `ZaakeigenschappenMap::buildEventLocation()`. An event can have more than
 * one route drawn on the map, so all of them are read and the result is the
 * union of the municipalities they cross, minus the start and end
 * municipalities of all routes together.
 *
 * Start and end are resolved separately ({@see self::boundaryMunicipalities()})
 * because they mean different things, even though both are excluded here. A
 * boundary municipality is not skipped for lack of interest: it needs a permit
 * of its own, and it either has the aanvraag already or the organiser gets a
 * second, full aanvraag for it (issue #9). Such an aanvraag is not a deelzaak
 * and is therefore not created here.
 *
 * Both aanvragen of one route event run this job, and they are deduplicated
 * against each other rather than one of them being skipped: see
 * {@see self::routeAanvraagIds()}.
 */
class CreateDoorkomstZaken implements ShouldQueue
{
    use Queueable;

    /**
     * Memoized omschrijving of the hoofdzaak's aanvraag informatieobjecttype, used
     * to recognise the aanvraag PDF when copying documents cross-instance. Resolved
     * lazily once per job run ({@see self::hoofdAanvraagOmschrijving()}).
     */
    private ?string $hoofdAanvraagOmschrijving = null;

    private bool $hoofdAanvraagResolved = false;

    /**
     * How far the deelzaak of the municipality in progress got, for the log line
     * when it fails: the connection it is sent to once that is resolved, and the
     * url of the ZGW zaak once that is created. Reset for every municipality.
     *
     * @var array{connection: ?string, zaak_url: ?string}
     */
    private array $attempt = ['connection' => null, 'zaak_url' => null];

    /**
     * Cap on the error text taken over from a failed response into the log.
     */
    private const RESPONSE_TEXT_MAX = 300;

    /**
     * Memoized ids of the aanvragen whose deelzaken count as already created
     * for this event ({@see self::routeAanvraagIds()}).
     *
     * @var list<string>|null
     */
    private ?array $routeAanvraagIds = null;

    public function __construct(public readonly Zaak $zaak) {}

    public function handle(ZaakeigenschappenMap $map): void
    {
        if (! $this->zaak->zgw_zaak_url || ! $this->zaak->zaaktype) {
            return;
        }
        if (! $this->zaak->triggersRouteCheck()) {
            return;
        }
        $state = FormState::fromSnapshot($this->zaak->form_state_snapshot ?? []);
        $lines = $this->extractLines($map->buildEventLocation($state));
        if ($lines === []) {
            return;
        }

        $engine = new PdoEngine(DB::connection()->getPdo());
        $checkIntersects = new CheckIntersects($engine);

        $hoofdZaakMuniBrk = $this->zaak->municipality?->brk_identification;

        $passing = $this->passingMunicipalities($lines, $checkIntersects)
            ->reject(fn ($m) => $hoofdZaakMuniBrk && $m->brk_identification === $hoofdZaakMuniBrk);
        if ($passing->isEmpty()) {
            return;
        }

        $hoofdConnectionName = $this->zaak->zgwConnectionName();

        $ozZaak = ZaakReadModel::fromArray(ZgwResource::byUrl(
            $hoofdConnectionName,
            $this->zaak->zgw_zaak_url.'?expand=zaakobjecten,eigenschappen,rollen,zaakinformatieobjecten'
        ));

        // The initiator is rebuilt from the form's aanvrager data (same source as
        // the hoofdzaak), not copied from the hoofdzaak ZGW rol: that rol's
        // betrokkeneIdentificatie is empty and its betrokkene url is not portable
        // across instances.
        $initiator = $map->buildInitiator($state);

        $failed = [];
        $firstFailure = null;
        $anyIncomplete = false;

        foreach ($passing as $muniRef) {
            $this->attempt = ['connection' => null, 'zaak_url' => null];

            try {
                $this->createDeelzaakFor($hoofdConnectionName, $ozZaak, $muniRef, $state, $initiator);
            } catch (ZaaktypeConnectionMismatchException $e) {
                // One municipality's koppeling being inconsistent must not keep the
                // other municipalities on the route from getting their deelzaak, so
                // this is reported and skipped rather than failing the whole job.
                // Creating a deelzaak is idempotent per (hoofdzaak x zaaktype), so a
                // rerun after the koppeling is corrected still creates the missing one.
                report($e);
            } catch (Throwable $e) {
                // Any other failure (typically an error response from the receiving
                // ZGW API) is isolated to this municipality as well, so the ones
                // after it on the route still get their deelzaak. Unlike a mismatch
                // it does fail the job once the loop is done, see below.
                $this->logFailedDeelzaak($muniRef, $e);
                report($e);

                $failed[] = (string) $muniRef->brk_identification;
                $firstFailure ??= $e;
                $anyIncomplete = $anyIncomplete || $e instanceof DoorkomstDeelzaakIncompleteException;
            }
        }

        // Failing at the end keeps the missing and incomplete deelzaken visible
        // as a failed job. The idempotency check in createDeelzaakFor() skips
        // every municipality that already has its deelzaak, so a retry only
        // creates the ones that are still missing.
        if ($firstFailure !== null) {
            $exception = DoorkomstZakenIncompleteException::forHoofdzaak(
                zaakId: $this->zaak->id,
                failedMunicipalities: $failed,
                attempted: $passing->count(),
                previous: $firstFailure,
                retriedAutomatically: ! $anyIncomplete,
                publicId: $this->zaak->public_id,
            );

            // A retry never repairs an incomplete deelzaak: it skips it and, once
            // nothing else fails, succeeds and removes the failed job again. So
            // as soon as one deelzaak is incomplete the job is marked as failed
            // without a retry, also when another municipality is still missing
            // its deelzaak; the exception message says how to create those.
            // When deelzaken are only missing, the job throws so the queue's
            // retry can create them.
            if ($anyIncomplete) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }
    }

    /**
     * Log a municipality whose deelzaak could not be created.
     *
     * The line carries what is needed to tell the cause apart: the municipality,
     * the connection the deelzaak was sent to, and a summary of the error
     * response. The request payload is deliberately left out, as it holds the
     * aanvrager's details, and so is the raw response body; see
     * {@see self::responseSummary()}.
     *
     * zaak_url is set when the deelzaak was already created in ZGW before its
     * registration could be completed. It is registered locally right after its
     * creation, so a retry completes that registration instead of creating the
     * deelzaak a second time.
     */
    private function logFailedDeelzaak(Municipality $muniRef, Throwable $e): void
    {
        Log::error('CreateDoorkomstZaken: failed to create the deelzaak for a municipality; continuing with the next one.', [
            'zaak_id' => $this->zaak->id,
            'municipality' => $muniRef->brk_identification,
            'connection' => $this->attempt['connection'],
            'zaak_url' => $this->attempt['zaak_url'],
            'exception' => $e::class,
            'response' => $this->responseSummary($e),
        ]);
    }

    /**
     * A summary of the error response of a failed ZGW call, without anything
     * that can echo what was sent.
     *
     * A ZGW error body ("Fout") is reduced to its generic fields plus the name
     * and code of every invalid parameter; the reason texts are left out, as a
     * validator can quote the rejected value in them. A body that is not JSON
     * (an error page from a proxy or the application server) is reduced to the
     * start of its text, which is where such a page names the error.
     *
     * @return array<string, mixed>
     */
    private function responseSummary(Throwable $e): array
    {
        if (! $e instanceof ApiRequestException) {
            return [];
        }

        $response = $e->getResponse();
        $body = $response->json();

        if (! is_array($body)) {
            $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($response->body())));

            return [
                'status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'text' => mb_substr($text, 0, self::RESPONSE_TEXT_MAX),
            ];
        }

        $invalidParams = [];
        foreach ((array) ($body['invalidParams'] ?? []) as $param) {
            if (is_array($param)) {
                $invalidParams[] = [
                    'name' => self::scalarOrNull($param['name'] ?? null),
                    'code' => self::scalarOrNull($param['code'] ?? null),
                ];
            }
        }

        $detail = self::scalarOrNull($body['detail'] ?? null);

        return [
            'status' => $response->status(),
            'code' => self::scalarOrNull($body['code'] ?? null),
            'title' => self::scalarOrNull($body['title'] ?? null),
            'detail' => $detail === null ? null : mb_substr($detail, 0, self::RESPONSE_TEXT_MAX),
            'invalid_params' => $invalidParams,
        ];
    }

    private static function scalarOrNull(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * All routes drawn on the map, parsed with the very same parser the submit
     * flow uses. That parser understands both the current map state (one
     * FeatureCollection holding N routes) and the older shapes kept in existing
     * drafts, so the job and the submit flow cannot disagree about what "the
     * routes" are.
     *
     * @param  array<string, mixed>  $eventLocation
     * @return list<Geometry>
     */
    private function extractLines(array $eventLocation): array
    {
        $line = $eventLocation['line'] ?? null;
        if (empty($line) || $line === 'None') {
            return [];
        }

        return array_values(array_filter(
            EventLocationGeometryBuilder::parseLines($line),
            static fn (Geometry $geometry) => ! $geometry->isEmpty(),
        ));
    }

    /**
     * This zaak plus the aanvragen of the same route event: the one it
     * continues and the one that continues it (issue #9). Either direction is
     * read, so a rerun of this job on the first aanvraag -- after a retry or
     * from the console command -- does not duplicate what the second one
     * already created.
     *
     * Memoized: this runs once per candidate municipality otherwise.
     *
     * @return list<string>
     */
    private function routeAanvraagIds(): array
    {
        return $this->routeAanvraagIds ??= array_values(array_unique(array_merge(
            [$this->zaak->id],
            $this->zaak->vervolgtRouteAanvraag()->pluck('zaken.id')->all(),
            $this->zaak->routeVervolgdDoor()->pluck('zaken.id')->all(),
        )));
    }

    /**
     * The union of the municipalities the routes pass through, minus the start
     * and end municipalities of ALL routes. The exclusion is deliberately global
     * and not per route: a municipality where any route begins or ends is a
     * start or end municipality for this event, so it never gets a doorkomst
     * deelzaak, not even when another route merely passes through it.
     *
     * @param  list<Geometry>  $lines
     * @return Collection<int, Municipality>
     */
    private function passingMunicipalities(array $lines, CheckIntersects $checkIntersects): Collection
    {
        $boundaries = $this->boundaryMunicipalities($lines, $checkIntersects);
        $excluded = array_merge($boundaries['start'], $boundaries['end']);

        $passing = new Collection;
        foreach ($lines as $line) {
            $passing = $passing->merge($checkIntersects->checkIntersectsWithModels($line));
        }

        return $passing
            ->reject(fn ($m) => in_array($m->brk_identification, $excluded, true))
            ->unique('brk_identification')
            ->values();
    }

    /**
     * The municipalities the routes begin and end in, kept apart. Both are
     * excluded from the doorkomst deelzaken, but for different reasons: the
     * start municipality is where the aanvraag itself is filed, while the end
     * municipality needs a permit of its own and gets a second, full aanvraag
     * instead (issue #9). Keeping them apart means the two reasons can be read
     * and tested separately instead of being inferred from one flat list.
     *
     * A municipality that is both (one route starts there, another ends there)
     * appears in both lists; the union is what the exclusion uses, so the
     * outcome does not depend on the order.
     *
     * @param  list<Geometry>  $lines
     * @return array{start: list<string>, end: list<string>}
     */
    private function boundaryMunicipalities(array $lines, CheckIntersects $checkIntersects): array
    {
        $start = [];
        $end = [];

        foreach ($lines as $line) {
            $points = $this->boundaryPoints($line);

            foreach ($points['start'] as $point) {
                foreach ($checkIntersects->checkIntersectsWithModels($point) as $municipality) {
                    $start[] = $municipality->brk_identification;
                }
            }

            foreach ($points['end'] as $point) {
                foreach ($checkIntersects->checkIntersectsWithModels($point) as $municipality) {
                    $end[] = $municipality->brk_identification;
                }
            }
        }

        return [
            'start' => array_values(array_unique($start)),
            'end' => array_values(array_unique($end)),
        ];
    }

    /**
     * Start and end points of a route, kept apart. A route drawn as a
     * MultiLineString has no start point of its own, so its parts are walked
     * instead and every part contributes its own pair — unchanged from when
     * both ends went into one flat list, only sorted by which end they are.
     *
     * @return array{start: list<Point>, end: list<Point>}
     */
    private function boundaryPoints(Geometry $geometry): array
    {
        if ($geometry instanceof Curve) {
            return $geometry->isEmpty()
                ? ['start' => [], 'end' => []]
                : ['start' => [$geometry->startPoint()], 'end' => [$geometry->endPoint()]];
        }

        if ($geometry instanceof GeometryCollection) {
            $start = [];
            $end = [];
            foreach ($geometry->geometries() as $part) {
                $partPoints = $this->boundaryPoints($part);
                foreach ($partPoints['start'] as $point) {
                    $start[] = $point;
                }
                foreach ($partPoints['end'] as $point) {
                    $end[] = $point;
                }
            }

            return ['start' => $start, 'end' => $end];
        }

        return ['start' => [], 'end' => []];
    }

    /**
     * Last guard before anything is sent to the target connection: the doorkomst
     * zaaktype url must be hosted by the connection the deelzaak is created on.
     *
     * It sits after the connection fallback in
     * {@see Municipality::resolveDoorkomstZaaktype()}, which keeps zaaktype and
     * connection together whenever it can, so this only fires where that could not
     * resolve it. Every call it precedes uses this one url -- the create payload
     * and the catalogi lookups for eigenschappen, roltypen, informatieobjecttypen
     * and statustypen -- so refusing here keeps all of them off an instance that
     * cannot resolve it. Sending it anyway produces a validation error from the
     * receiving side that names neither of the two configurations involved.
     *
     * @throws ZaaktypeConnectionMismatchException
     */
    private function assertZaaktypeBelongsToConnection(string $connectionName, Zaaktype $doorkomstZaaktype): void
    {
        $zaaktypeUrl = (string) $doorkomstZaaktype->zgw_zaaktype_url;

        if (app(ZgwConnectionResolver::class)->connectionServesUrl($connectionName, $zaaktypeUrl)) {
            return;
        }

        Log::error('CreateDoorkomstZaken: doorkomst zaaktype url does not belong to the connection the deelzaak is created on; not creating it.', [
            'municipality_id' => $doorkomstZaaktype->municipality_id,
            'connection' => $connectionName,
            'zaaktype_connection' => $doorkomstZaaktype->getAttribute('connection'),
            'zaaktype_id' => $doorkomstZaaktype->id,
            'zaaktype_url' => $zaaktypeUrl,
        ]);

        throw new ZaaktypeConnectionMismatchException(
            zaaktypeUrl: $zaaktypeUrl,
            connectionName: $connectionName,
            zaaktypeId: $doorkomstZaaktype->id,
            municipalityId: $doorkomstZaaktype->municipality_id,
        );
    }

    /**
     * @param  array<string, mixed>  $initiator  output of ZaakeigenschappenMap::buildInitiator()
     */
    private function createDeelzaakFor(string $hoofdConnectionName, ZaakReadModel $hoofdZaak, Municipality $muniRef, FormState $state, array $initiator): void
    {
        /** @var Municipality|null $municipality */
        $municipality = Municipality::where('brk_identification', $muniRef->brk_identification)->first();

        if (! $municipality) {
            return;
        }

        // Resolve via the role=Doorkomst blueprint (own-instance municipalities)
        // with a fallback to the legacy doorkomst_zaaktype_id. A municipality
        // without any doorkomst zaaktype configured gets no deelzaak.
        $doorkomstZaaktype = $municipality->resolveDoorkomstZaaktype();
        if (! $doorkomstZaaktype) {
            return;
        }

        // Idempotency: never create a second doorkomst zaak for the same
        // (hoofdzaak × zaaktype). Tracked locally because the ZGW hoofdzaak/deelzaak
        // relationship does not exist for cross-instance doorkomst zaken.
        //
        // The two aanvragen of one route event count as one hoofdzaak here
        // (issue #9). They describe the same event, so a municipality that
        // already has a deelzaak from either of them must not get a second one,
        // while a municipality that only the second route reaches still gets
        // its own. Skipping the whole job for the second aanvraag would be
        // wrong: the organiser may edit the route in that second form, and the
        // two municipalities may differ over whether the route check runs at
        // all.
        $existingForEvent = Zaak::query()
            ->whereIn('hoofdzaak_id', $this->routeAanvraagIds())
            ->where('zaaktype_id', $doorkomstZaaktype->id)
            ->get();
        if ($existingForEvent->isNotEmpty()) {
            // A deelzaak that an earlier attempt created and registered, but
            // never got to read back, is completed now instead of created again.
            // Only one of this zaak's own: completing reads the reference data
            // of the hoofdzaak, so a deelzaak of the other aanvraag is left to
            // a run on that aanvraag, which knows its own hoofdzaak.
            $existing = $existingForEvent->first(
                fn (Zaak $deelzaak): bool => (string) $deelzaak->hoofdzaak_id === (string) $this->zaak->id,
            );
            if ($existing !== null && $existing->public_id === null && filled($existing->zgw_zaak_url)) {
                // Read it back from the connection it was created on, which the
                // registration recorded; the zaaktype may resolve elsewhere by now.
                // A municipality's own connection is only defined once the
                // resolver has registered it, so that is done first.
                app(ZgwConnectionResolver::class)->forMunicipality($municipality);
                $recorded = (string) $existing->zgw_connection;
                $existingConnection = $recorded !== '' && config("zgw.connections.{$recorded}") !== null
                    ? $recorded
                    : $doorkomstZaaktype->zgwConnectionName();
                $this->attempt['connection'] = $existingConnection;
                $this->attempt['zaak_url'] = (string) $existing->zgw_zaak_url;

                $this->completeDeelzaak(
                    $existing,
                    $existingConnection,
                    (string) $existing->zgw_zaak_url,
                    MunicipalityZaaktypeMapping::forZaaktypeInRole($doorkomstZaaktype, ZaaktypeRole::Doorkomst),
                );
            }

            return;
        }

        // The deelzaak is created in the connection that hosts its doorkomst
        // zaaktype: the municipality's own instance when it has its own doorkomst
        // zaaktype, or main when it falls back to a main one. This keeps the
        // deelzaak and its zaaktype in the same instance. Reads from the hoofdzaak
        // keep using the hoofdzaak connection.
        $deelConnectionName = $doorkomstZaaktype->zgwConnectionName();
        $this->attempt['connection'] = $deelConnectionName;

        $this->assertZaaktypeBelongsToConnection($deelConnectionName, $doorkomstZaaktype);

        $deelConnection = Zgw::connection($deelConnectionName);

        // The koppeling of the doorkomst zaaktype decides how its catalogus names
        // the eigenschappen, both when writing them and when reading them back.
        $deelMapping = MunicipalityZaaktypeMapping::forZaaktypeInRole($doorkomstZaaktype, ZaaktypeRole::Doorkomst);

        // The deelzaak acts as the organisation of the connection it is created
        // on, just like the hoofdzaak does in CreateZaakInZGW. On the hoofdzaak's
        // own connection this is the same RSIN the hoofdzaak carries.
        $bronorganisatie = ZgwConnectionConfig::bronorganisatie($deelConnectionName);

        $payload = [
            'zaaktype' => $doorkomstZaaktype->zgw_zaaktype_url,
            'bronorganisatie' => $bronorganisatie,
            'verantwoordelijkeOrganisatie' => $bronorganisatie,
            'startdatum' => $hoofdZaak->startdatum,
            'omschrijving' => $hoofdZaak->omschrijving,
            'zaakgeometrie' => $hoofdZaak->zaakgeometrie,
        ];

        // The intermediate stops of the route that lie in this municipality,
        // so the receiving zaaksysteem shows them on the zaak itself. Left out
        // when there are none, which keeps the payload as it was.
        $toelichting = Tussenstops::toelichting(
            Tussenstops::inMunicipality(Tussenstops::submitted($state), (string) $municipality->brk_identification),
        );
        if ($toelichting !== null) {
            $payload['toelichting'] = $toelichting;
        }

        // ZGW only relates hoofdzaak/deelzaak within one instance: OpenZaak
        // validates the hoofdzaak as one of its own zaken. Only link it when the
        // doorkomst zaaktype lives in the same instance as the hoofdzaak; otherwise
        // create a standalone zaak (the relationship is kept locally via hoofdzaak_id).
        if ($deelConnectionName === $hoofdConnectionName) {
            $payload['hoofdzaak'] = $hoofdZaak->url;
        }

        $response = $deelConnection->zaken()->zaken()->store($payload);

        $newZaakUrl = $response['url'] ?? null;
        if (! $newZaakUrl) {
            Log::error('CreateDoorkomstZaken: failed to create deelzaak', [
                'hoofdzaak' => $hoofdZaak->url,
                'municipality' => $municipality->brk_identification,
            ]);

            return;
        }
        $this->attempt['zaak_url'] = (string) $newZaakUrl;

        // Register the deelzaak locally as soon as it exists in ZGW. The
        // idempotency check above only sees local records, so a deelzaak that
        // was registered only once every later step had succeeded was created a
        // second time by every retry after a failure in between.
        $deelzaak = $this->registerDeelzaak($response, (string) $newZaakUrl, $doorkomstZaaktype, $deelConnectionName, $state);

        // No step depends on another (the initial status needs no rol or
        // document), so each one is tried on its own and a failing step does
        // not cost the deelzaak the ones after it.
        $context = [
            'municipality' => $municipality->brk_identification,
            'connection' => $deelConnectionName,
            'zaak_url' => $newZaakUrl,
        ];
        $failures = array_filter([
            'eigenschappen' => $this->runDeelzaakStep('eigenschappen', $context, fn () => $this->copyZaakeigenschappen($deelConnection, $hoofdZaak, $newZaakUrl, $doorkomstZaaktype, $deelMapping)),
            'initiator' => $this->runDeelzaakStep('initiator', $context, fn () => $this->createInitiator($deelConnectionName, $deelConnection, $newZaakUrl, $doorkomstZaaktype, $state, $initiator)),
            'documenten' => $this->runDeelzaakStep('documenten', $context, fn () => $this->copyDocumenten($hoofdConnectionName, $deelConnectionName, $deelConnection, $hoofdZaak, $newZaakUrl, $doorkomstZaaktype)),
            'status' => $this->runDeelzaakStep('status', $context, fn () => $this->createInitieleStatus($deelConnection, $newZaakUrl, $doorkomstZaaktype)),
        ]);

        try {
            $this->completeDeelzaak($deelzaak, $deelConnectionName, (string) $newZaakUrl, $deelMapping);
        } catch (Throwable $e) {
            // Without failed steps an unfinished registration is only missing
            // its read-back, which a retry completes, so the failure is passed
            // on for the queue's retry. With failed steps the deelzaak is
            // incomplete as well, and that must not be hidden behind a retry
            // that would succeed: the registration counts as one more failed
            // step instead. A manual retry of the failed job still completes
            // the registration.
            if ($failures === []) {
                throw $e;
            }

            Log::error('CreateDoorkomstZaken: completing the registration of an incomplete deelzaak failed.', [
                'zaak_id' => $this->zaak->id,
                ...$context,
                'step' => 'registratie',
                'exception' => $e::class,
                'response' => $this->responseSummary($e),
            ]);
            report($e);

            $failures['registratie'] = $e;
        }

        // The deelzaak is registered, so a retry skips it and cannot repair a
        // failed step. The municipality still counts as failed, so the job ends
        // as failed and the incomplete deelzaak stays visible.
        if ($failures !== []) {
            throw DoorkomstDeelzaakIncompleteException::forSteps((string) $newZaakUrl, array_keys($failures), array_values($failures)[0]);
        }
    }

    /**
     * Run one step on a deelzaak that has already been created and registered.
     *
     * A failure is logged with the name of the step and reported, and returned
     * so the caller can mark the deelzaak as incomplete once every other step
     * has had its turn.
     *
     * @param  array<string, mixed>  $context  municipality, connection and zaak_url of the deelzaak
     * @param  Closure(): void  $step
     */
    private function runDeelzaakStep(string $name, array $context, Closure $step): ?Throwable
    {
        try {
            $step();

            return null;
        } catch (Throwable $e) {
            Log::error('CreateDoorkomstZaken: a step on the created deelzaak failed; continuing with the next step.', [
                'zaak_id' => $this->zaak->id,
                ...$context,
                'step' => $name,
                'exception' => $e::class,
                'response' => $this->responseSummary($e),
            ]);
            report($e);

            return $e;
        }
    }

    /**
     * Register a deelzaak that was just created in ZGW, before anything else is
     * written onto it.
     *
     * The record is saved without model events: the zaak observer notifies the
     * handlers and derives concept advice questions from the reference data,
     * which is only complete once the deelzaak has been read back. Those hooks
     * run in {@see self::completeDeelzaak()}. For the same reason the observer
     * cannot fill `zgw_connection`, so it is set here to the connection the
     * deelzaak was created on, which is the answer the observer would give.
     * Saving quietly also skips the model's own activity log entry, so the
     * created entry with the initial values is written here explicitly.
     *
     * Until then the reference data holds what is known without the read-back:
     * the evenement fields of the hoofdzaak, the organisator and the per-day
     * times. `public_id` stays empty until the read-back fills it, which marks
     * a registration that an interrupted attempt left unfinished.
     *
     * @param  array<string, mixed>  $response  the ZGW response to creating the deelzaak
     */
    private function registerDeelzaak(array $response, string $newZaakUrl, Zaaktype $doorkomstZaaktype, string $deelConnectionName, FormState $state): Zaak
    {
        $zaaktypeUrl = $response['zaaktype'] ?? null;
        $registratiedatum = $response['registratiedatum'] ?? null;

        $deelzaak = new Zaak([
            'public_id' => null,
            'zgw_connection' => $deelConnectionName,
            'zgw_zaak_url' => $newZaakUrl,
            'zaaktype_id' => $doorkomstZaaktype->id,
            'role' => ZaaktypeRole::Doorkomst,
            'hoofdzaak_id' => $this->zaak->id, // local hoofdzaak link (works cross-instance)
            'zgw_zaaktype_url' => is_string($zaaktypeUrl) ? $zaaktypeUrl : $doorkomstZaaktype->zgw_zaaktype_url,
            'data_object_url' => null, // the Objects API is no longer part of the new flow
            'organisation_id' => $this->zaak->organisation_id,
            'organiser_user_id' => $this->zaak->organiser_user_id,
            'reference_data' => $this->deelzaakReferenceData(
                [],
                is_string($registratiedatum) && $registratiedatum !== '' ? $registratiedatum : now()->toDateString(),
                '',
                '',
            ),
            // Deelzaken carry the same snapshot so they can perform follow-up
            // actions on their own, without depending on the hoofdzaak.
            'form_state_snapshot' => $state->toSnapshot(),
        ]);
        $deelzaak->saveQuietly();

        // The same entry the model would log on a regular create: the loggable
        // attributes as configured in Zaak::getActivitylogOptions().
        activity()
            ->event('created')
            ->performedOn($deelzaak)
            ->withProperties($deelzaak->attributeValuesToBeLogged('created'))
            ->log('created');

        return $deelzaak;
    }

    /**
     * Complete the local registration of a deelzaak from what ZGW now holds,
     * and run the zaak observer's creation hooks that were held back in
     * {@see self::registerDeelzaak()}.
     */
    private function completeDeelzaak(Zaak $deelzaak, string $deelConnectionName, string $newZaakUrl, ?MunicipalityZaaktypeMapping $deelMapping): void
    {
        $newOzZaak = ZaakReadModel::fromArray(ZgwResource::byUrl(
            $deelConnectionName,
            $newZaakUrl.'?expand=zaakobjecten,eigenschappen,status,status.statustype,rollen'
        ));

        $deelzaak->fill([
            'public_id' => $newOzZaak->identificatie,
            'zgw_zaaktype_url' => $newOzZaak->zaaktype, // snapshot of the version used
            'reference_data' => $this->deelzaakReferenceData(
                // Read back through the koppeling first: the deelzaak returns its
                // eigenschappen under the namen its own catalogus uses, and a
                // naam that is not translated back to its logical key is dropped
                // by ZaakReferenceData. Dates come back in the ZGW wire form and
                // are turned into the ISO 8601 the reference data stores.
                ZaakReferenceData::normalizeEigenschapDates(
                    ZaaktypeBlueprint::logicalEigenschappen($deelMapping, $newOzZaak->eigenschappen_key_value),
                    $this->zaak->reference_data->toArray(),
                ),
                $newOzZaak->registratiedatum ?? now()->toDateString(),
                $newOzZaak->status_name ?? '',
                $newOzZaak->statustype_url ?? '',
            ),
        ])->save();

        app(ZaakObserver::class)->created($deelzaak);
    }

    /**
     * The reference data of a deelzaak: its own eigenschappen, completed with
     * the evenement fields of the hoofdzaak, plus the fields that do not exist
     * as a zaakeigenschap.
     *
     * @param  array<string, mixed>  $eigenschappen  logical key => value, dates as ISO 8601
     */
    private function deelzaakReferenceData(array $eigenschappen, string $registratiedatum, string $statusName, string $statustypeUrl): ZaakReferenceData
    {
        return new ZaakReferenceData(
            ...array_merge(
                $this->withHoofdzaakFallbacks($eigenschappen),
                [
                    'registratiedatum' => $registratiedatum,
                    'status_name' => $statusName,
                    'statustype_url' => $statustypeUrl,
                    'organisator' => $this->resolveOrganisatorLabel(),
                    // Per-day times of a multi-day event do not exist as a
                    // zaakeigenschap, so carry them over from the parent case
                    // directly.
                    'dagen_evenement' => $this->zaak->reference_data->dagen_evenement,
                    'dagen_opbouw' => $this->zaak->reference_data->dagen_opbouw,
                    'dagen_afbouw' => $this->zaak->reference_data->dagen_afbouw,
                ]
            )
        );
    }

    /**
     * The logical eigenschappen a deelzaak takes from the hoofdzaak when its own
     * doorkomst zaaktype does not carry them.
     *
     * All three describe the event itself rather than the deelzaak, so they are
     * the same on every deelzaak of one aanvraag. The event name is the one that
     * is visible everywhere: it names the zaak in the lists, the exports and the
     * notifications, so a doorkomst zaaktype whose catalogus does not know the
     * eigenschap left every deelzaak of that route nameless.
     *
     * @var array<int, string>
     */
    private const HOOFDZAAK_FALLBACK_KEYS = [
        'start_evenement',
        'eind_evenement',
        'naam_evenement',
    ];

    /**
     * The logical eigenschappen of the hoofdzaak that are never copied onto a
     * deelzaak, see {@see self::copyZaakeigenschappen()}.
     *
     * @var array<int, string>
     */
    private const HOOFDZAAK_ONLY_KEYS = [
        'risico_classificatie',
        'risico_toelichting',
    ];

    /**
     * Fill in the evenement fields for the deelzaak registration when the
     * doorkomst zaaktype does not carry the matching eigenschappen (or the
     * hoofdzaak had nothing to copy). The hoofdzaak reference_data always holds
     * them: it is built from the form state ({@see MapFormStateToReferenceData}),
     * not from ZGW.
     *
     * Eigenschappen that the deelzaak does have always win, so a complete
     * zaaktype produces exactly the same reference_data as before.
     *
     * @param  array<string, mixed>  $eigenschappen
     * @return array<string, mixed>
     */
    private function withHoofdzaakFallbacks(array $eigenschappen): array
    {
        foreach (self::HOOFDZAAK_FALLBACK_KEYS as $key) {
            if (($eigenschappen[$key] ?? '') !== '') {
                continue;
            }

            $fallback = $this->zaak->reference_data->{$key};

            if (is_string($fallback) && $fallback !== '') {
                $eigenschappen[$key] = $fallback;
            }
        }

        return $eigenschappen;
    }

    /**
     * The organisator label for the deelzaak, taken from the submitted aanvraag
     * by way of the local hoofdzaak. It is deliberately not derived from the
     * hoofdzaak ZGW rol: that rol's betrokkeneIdentificatie comes back empty on
     * instances that do not expose it (OneGround/RX Mission), which left the
     * organisator column and the export empty on every doorkomst zaak.
     *
     * The fallback mirrors MapFormStateToReferenceData::organisator() for
     * hoofdzaken whose reference_data predates that field.
     */
    private function resolveOrganisatorLabel(): string
    {
        $organisator = $this->zaak->reference_data->organisator;
        if (is_string($organisator) && $organisator !== '') {
            return $organisator;
        }

        $organisation = $this->zaak->organisation;
        if ($organisation && ! $organisation->isPersonal()) {
            return (string) $organisation->name;
        }

        return (string) ($this->zaak->organiserUser?->name);
    }

    /**
     * Copy the hoofdzaak eigenschappen onto the deelzaak.
     *
     * The two zaaktypen can have their own koppeling, so the same eigenschap can
     * carry a different naam on each side. Matching the hoofdzaak naam against
     * the deel catalogus directly therefore silently skips values whenever one
     * of the two renames. The naam is routed through the logical key instead:
     * hoofdzaak naam, logical key, deel naam.
     *
     * The value is read back from the hoofdzaak in the wire form of the
     * hoofdzaak catalogus, which need not be the form the deel catalogus
     * expects: a date on one side can be a date-time on the other, and a
     * backend that enforces the formaat rejects the eigenschap. Each value is
     * therefore formatted for the eigenschap of the receiving zaaktype, the same
     * way {@see AddZaakeigenschappenZGW} formats the hoofdzaak eigenschappen.
     */
    private function copyZaakeigenschappen(ZgwConnection $deelConnection, ZaakReadModel $ozZaak, string $newZaakUrl, Zaaktype $doorkomstZaaktype, ?MunicipalityZaaktypeMapping $deelMapping): void
    {
        $newUuid = basename($newZaakUrl);
        $catalogi = $deelConnection->catalogi()->eigenschappen()->index(['zaaktype' => $doorkomstZaaktype->zgw_zaaktype_url])
            ->collect()
            ->map(fn ($e) => EigenschapData::from($e));

        $hoofdMapping = $this->zaak->zaaktypeMapping();
        $eigenschappen = ZaaktypeBlueprint::logicalEigenschappen($hoofdMapping, $ozZaak->eigenschappen_key_value);

        // The deelzaak is a route passage, whatever kind of aanvraag the
        // hoofdzaak is, so its aanvraagtype is not copied over.
        $eigenschappen[ZaakeigenschappenMap::AANVRAAG_TYPE] = ZaakeigenschappenMap::aanvraagTypeWaarde(ZaaktypeRole::Doorkomst);

        // The risico classificatie (and its toelichting) is assessed for the
        // event on the hoofdzaak and does not apply to a doorkomst zaak.
        foreach (self::HOOFDZAAK_ONLY_KEYS as $key) {
            unset($eigenschappen[$key]);
        }

        foreach ($eigenschappen as $logicalKey => $waarde) {
            if (! $waarde) {
                continue;
            }
            $cat = $catalogi->firstWhere('naam', ZaaktypeBlueprint::eigenschapNaam($deelMapping, (string) $logicalKey));
            if (! $cat) {
                continue;
            }
            try {
                $deelConnection->zaken()->zaken()->zaakeigenschappen($newUuid)->store([
                    'zaak' => $newZaakUrl,
                    'eigenschap' => (string) $cat->url,
                    'waarde' => ZgwConnectionConfig::formatEigenschapWaarde(
                        (string) $waarde,
                        $cat->specificatie?->formaat?->value,
                    ),
                ]);
            } catch (ValidationException $e) {
                // One eigenschap the receiving zaaksysteem refuses as invalid
                // must not cost the deelzaak its other eigenschappen, and does
                // not make the deelzaak incomplete: it is reported instead,
                // without the value. Any other failure (authorisation,
                // transport, a server error) fails the eigenschappen step.
                $this->reportRejectedEigenschap((string) $cat->naam, $newZaakUrl, $e);
            }
        }
    }

    /**
     * Log and report one zaakeigenschap that could not be written onto the
     * deelzaak, with the catalogus naam and a summary of the error response.
     * The value is left out, see {@see DoorkomstZaakeigenschapRejectedException}.
     */
    private function reportRejectedEigenschap(string $eigenschap, string $newZaakUrl, Throwable $e): void
    {
        $response = $this->responseSummary($e);

        Log::warning('CreateDoorkomstZaken: a zaakeigenschap could not be written onto the deelzaak; continuing with the rest.', [
            'zaak_id' => $this->zaak->id,
            'zaak_url' => $newZaakUrl,
            'eigenschap' => $eigenschap,
            'exception' => $e::class,
            'response' => $response,
        ]);

        report(new DoorkomstZaakeigenschapRejectedException($eigenschap, $newZaakUrl, $response, $e));
    }

    /**
     * Register the initiator on the deelzaak from the form's aanvrager data,
     * mirroring the hoofdzaak initiator ({@see UpdateInitiatorZGW}).
     * The hoofdzaak ZGW rol is deliberately not copied: its betrokkeneIdentificatie
     * is empty and its betrokkene url points at the source instance.
     *
     * @param  array<string, mixed>  $initiator  output of ZaakeigenschappenMap::buildInitiator()
     */
    private function createInitiator(string $deelConnectionName, ZgwConnection $deelConnection, string $newZaakUrl, Zaaktype $doorkomstZaaktype, FormState $state, array $initiator): void
    {
        if ($initiator === []) {
            return;
        }

        $roltypen = $deelConnection->catalogi()->roltypen()->index(['zaaktype' => $doorkomstZaaktype->zgw_zaaktype_url]);
        $mapping = MunicipalityZaaktypeMapping::forZaaktypeInRole($doorkomstZaaktype, ZaaktypeRole::Doorkomst);
        $roltype = ZaaktypeBlueprint::initiatorRoltype($mapping, $roltypen);
        if (! $roltype) {
            Log::warning('CreateDoorkomstZaken: no initiator roltype', ['zaak' => $newZaakUrl]);

            return;
        }

        $rolData = InitiatorRolBuilder::build(
            $deelConnectionName,
            $newZaakUrl,
            $roltype['url'],
            $state,
            $initiator,
            InitiatorRolBuilder::anpIdentificatieForUser($this->zaak->organiser_user_id),
        );
        if ($rolData === null) {
            return;
        }

        $deelConnection->zaken()->rollen()->store($rolData);
    }

    private function copyDocumenten(string $hoofdConnectionName, string $deelConnectionName, ZgwConnection $deelConnection, ZaakReadModel $ozZaak, string $newZaakUrl, Zaaktype $doorkomstZaaktype): void
    {
        // Same instance: the informatieobject url is directly linkable. Cross
        // instance: the url lives in the hoofdzaak's documenten API, which the
        // target does not know, so each document is downloaded and re-created in the
        // target documenten API before linking (see copyDocumentToTargetInstance).
        $sameInstance = $deelConnectionName === $hoofdConnectionName;

        // Resolving a target informatieobjecttype is only needed cross-instance; the
        // source type url is not portable and must be re-mapped by omschrijving. The
        // mapping and the source-type omschrijvingen are resolved at most once here.
        $deelMapping = $sameInstance ? null : MunicipalityZaaktypeMapping::forZaaktypeInRole($doorkomstZaaktype, ZaaktypeRole::Doorkomst);
        $sourceTypeOmschrijvingen = [];
        $failedDocuments = 0;
        $firstDocumentFailure = null;

        $zios = Zgw::connection($hoofdConnectionName)->zaken()->zaakinformatieobjecten()->index(['zaak' => $ozZaak->url]);
        foreach ($zios as $zio) {
            $informatieobjectUrl = Arr::get($zio, 'informatieobject');
            if (! $informatieobjectUrl) {
                continue;
            }

            if ($sameInstance) {
                $deelConnection->zaken()->zaakinformatieobjecten()->store([
                    'zaak' => $newZaakUrl,
                    'informatieobject' => $informatieobjectUrl,
                ]);

                continue;
            }

            // A single failing document is logged, reported and skipped so the
            // remaining documents are still copied; once they all had their turn
            // the step fails, so the deelzaak counts as incomplete. A retry skips
            // a registered deelzaak and cannot copy this document after all, so
            // aborting here would lose the rest as well.
            try {
                $targetUrl = $this->copyDocumentToTargetInstance(
                    $hoofdConnectionName,
                    $deelConnectionName,
                    $deelConnection,
                    (string) $informatieobjectUrl,
                    $doorkomstZaaktype,
                    $deelMapping,
                    $sourceTypeOmschrijvingen,
                );
            } catch (Throwable $e) {
                Log::error('CreateDoorkomstZaken: failed to copy document to target instance', [
                    'zaak' => $newZaakUrl,
                    'informatieobject' => $informatieobjectUrl,
                    'exception' => $e->getMessage(),
                ]);
                report($e);

                $failedDocuments++;
                $firstDocumentFailure ??= $e;

                continue;
            }

            if ($targetUrl === null) {
                continue;
            }

            $deelConnection->zaken()->zaakinformatieobjecten()->store([
                'zaak' => $newZaakUrl,
                'informatieobject' => $targetUrl,
            ]);
        }

        // A document without a matching informatieobjecttype (null above) is a
        // configuration warning, not a failure; a document that failed to copy
        // fails the step.
        if ($firstDocumentFailure !== null) {
            throw new RuntimeException(
                sprintf('%d document(s) could not be copied to doorkomst deelzaak %s.', $failedDocuments, $newZaakUrl),
                0,
                $firstDocumentFailure,
            );
        }
    }

    /**
     * Download an enkelvoudiginformatieobject from the hoofdzaak's documenten API
     * and re-create it in the deelzaak's instance. Returns the new EIO url, or null
     * when no target informatieobjecttype could be resolved (document then skipped).
     *
     * @param  array<string, string>  $sourceTypeOmschrijvingen  memo: source type url => omschrijving
     */
    private function copyDocumentToTargetInstance(
        string $hoofdConnectionName,
        string $deelConnectionName,
        ZgwConnection $deelConnection,
        string $informatieobjectUrl,
        Zaaktype $doorkomstZaaktype,
        ?MunicipalityZaaktypeMapping $deelMapping,
        array &$sourceTypeOmschrijvingen,
    ): ?string {
        $eio = ZgwResource::byUrl($hoofdConnectionName, $informatieobjectUrl);

        $targetType = $this->resolveTargetInformatieobjecttype(
            $hoofdConnectionName,
            (string) ($eio['informatieobjecttype'] ?? ''),
            $doorkomstZaaktype,
            $deelMapping,
            $sourceTypeOmschrijvingen,
        );
        if ($targetType === null) {
            Log::warning('CreateDoorkomstZaken: no target informatieobjecttype for document copy', [
                'informatieobject' => $informatieobjectUrl,
                'zaaktype' => $doorkomstZaaktype->zgw_zaaktype_url,
            ]);

            return null;
        }

        $content = ZgwResource::downloadDocument($hoofdConnectionName, (string) ($eio['uuid'] ?? ''));

        $payload = [
            // The copy belongs to the organisation of the connection it is created
            // on, like the deelzaak itself, not to the hoofdzaak's organisation.
            'bronorganisatie' => ZgwConnectionConfig::bronorganisatie($deelConnectionName),
            'creatiedatum' => $eio['creatiedatum'] ?? now()->format('Y-m-d'),
            // Determined by the target connection, not copied from the source: the
            // source instance's confidentiality scheme need not match the target's,
            // so a copied value can be wrong on the deel connection.
            'vertrouwelijkheidaanduiding' => ZgwConnectionConfig::systemUploadDefault($deelConnectionName),
            'titel' => $eio['titel'] ?? ($eio['bestandsnaam'] ?? 'Document'),
            'auteur' => $eio['auteur'] ?? 'Onbekend',
            'taal' => $eio['taal'] ?? 'dut',
            'bestandsnaam' => $eio['bestandsnaam'] ?? '',
            'bestandsomvang' => strlen($content),
            'formaat' => ($eio['formaat'] ?? '') ?: 'application/octet-stream',
            'inhoud' => base64_encode($content),
            'informatieobjecttype' => $targetType,
            'indicatieGebruiksrecht' => false,
        ];

        // Preserve draft/definitief and the description when the source carries them.
        if (! empty($eio['status'])) {
            $payload['status'] = $eio['status'];
        }
        if (! empty($eio['beschrijving'])) {
            $payload['beschrijving'] = $eio['beschrijving'];
        }

        $response = $deelConnection->documenten()->enkelvoudiginformatieobjecten()->store($payload);

        $newUrl = $response['url'] ?? null;
        if (! $newUrl) {
            Log::error('CreateDoorkomstZaken: target documenten store returned no url', [
                'informatieobject' => $informatieobjectUrl,
            ]);

            return null;
        }

        return (string) $newUrl;
    }

    /**
     * Resolve the target-instance informatieobjecttype url for a copied document.
     * The source type url is not portable across instances, so match by omschrijving:
     * an exact omschrijving match on the deelzaaktype's types, else the aanvraag or
     * bijlage blueprint slot, else null.
     *
     * @param  array<string, string>  $sourceTypeOmschrijvingen  memo: source type url => omschrijving
     */
    private function resolveTargetInformatieobjecttype(
        string $hoofdConnectionName,
        string $sourceTypeValue,
        Zaaktype $doorkomstZaaktype,
        ?MunicipalityZaaktypeMapping $deelMapping,
        array &$sourceTypeOmschrijvingen,
    ): ?string {
        $types = $doorkomstZaaktype->documentTypesForUser();
        if ($types->isEmpty()) {
            return null;
        }

        $sourceOmschrijving = $this->sourceTypeOmschrijving($hoofdConnectionName, $sourceTypeValue, $sourceTypeOmschrijvingen);

        if ($sourceOmschrijving !== '') {
            $exact = $types->first(fn ($type) => property_exists($type, 'omschrijving') && $type->omschrijving === $sourceOmschrijving);
            if ($exact) {
                return (string) $exact->url;
            }
        }

        // The aanvraag PDF maps to the deelzaaktype's aanvraag slot; anything else is
        // treated as a bijlage.
        $isAanvraag = $sourceOmschrijving !== '' && $sourceOmschrijving === $this->hoofdAanvraagOmschrijving();
        $target = $isAanvraag
            ? ZaaktypeBlueprint::aanvraagInformatieobjecttype($deelMapping, $types)
            : ZaaktypeBlueprint::bijlageInformatieobjecttype($deelMapping, $types);

        return $target ? (string) $target->url : null;
    }

    /**
     * The omschrijving of a source informatieobjecttype value: a followable url is
     * fetched (and memoized), an inline value is the omschrijving itself.
     *
     * @param  array<string, string>  $memo  source type url => omschrijving
     */
    private function sourceTypeOmschrijving(string $hoofdConnectionName, string $value, array &$memo): string
    {
        if ($value === '') {
            return '';
        }
        if (! str_starts_with($value, 'http')) {
            return $value;
        }
        if (array_key_exists($value, $memo)) {
            return $memo[$value];
        }

        $type = ZgwResource::byUrl($hoofdConnectionName, $value);

        return $memo[$value] = (string) ($type['omschrijving'] ?? '');
    }

    /**
     * The omschrijving of the hoofdzaak's aanvraag informatieobjecttype, resolved
     * from its own zaaktype blueprint and memoized for the whole job run.
     */
    private function hoofdAanvraagOmschrijving(): ?string
    {
        if ($this->hoofdAanvraagResolved) {
            return $this->hoofdAanvraagOmschrijving;
        }
        $this->hoofdAanvraagResolved = true;

        $zaaktype = $this->zaak->zaaktype;
        if (! $zaaktype) {
            return $this->hoofdAanvraagOmschrijving = null;
        }

        $mapping = $this->zaak->zaaktypeMapping();
        $aanvraag = ZaaktypeBlueprint::aanvraagInformatieobjecttype($mapping, $zaaktype->documentTypesForUser());

        return $this->hoofdAanvraagOmschrijving = ($aanvraag && property_exists($aanvraag, 'omschrijving'))
            ? $aanvraag->omschrijving
            : null;
    }

    private function createInitieleStatus(ZgwConnection $deelConnection, string $newZaakUrl, Zaaktype $doorkomstZaaktype): void
    {
        $statustypen = $deelConnection->catalogi()->statustypen()->index(['zaaktype' => $doorkomstZaaktype->zgw_zaaktype_url])->collect();
        $mapping = MunicipalityZaaktypeMapping::forZaaktypeInRole($doorkomstZaaktype, ZaaktypeRole::Doorkomst);
        $initieel = ZaaktypeBlueprint::initialStatustype($mapping, $statustypen);
        if (! $initieel) {
            Log::warning('CreateDoorkomstZaken: no statustype', ['zaak' => $newZaakUrl]);

            return;
        }

        $deelConnection->zaken()->statussen()->store([
            'zaak' => $newZaakUrl,
            'statustype' => $initieel['url'],
            'datumStatusGezet' => now()->toIso8601String(),
        ]);
    }
}
