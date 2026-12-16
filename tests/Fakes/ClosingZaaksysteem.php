<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A zaaksysteem for the tests of closing a zaak: one zaak (uuid 1) whose
 * resultaat, status and einddatum the test sets, and the writes that close it.
 */
final class ClosingZaaksysteem
{
    public const REQUESTED_TYPE = 'https://zgw.example.com/catalogi/api/v1/resultaattypen/1';

    public const OTHER_TYPE = 'https://zgw.example.com/catalogi/api/v1/resultaattypen/2';

    public const EIND_STATUSTYPE = 'https://zgw.example.com/catalogi/api/v1/statustypen/3';

    public const OPEN_STATUSTYPE = 'https://zgw.example.com/catalogi/api/v1/statustypen/2';

    /**
     * The state of an open zaak without a resultaat, for the test to change.
     */
    public static function state(): object
    {
        return (object) [
            'resultaattype' => null,
            'expand' => true,
            'einddatum' => null,
            'statustype' => self::OPEN_STATUSTYPE,
            'resultaatAfterPost' => null,
            'resultaatPost' => Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/resultaten/9'], 201),
            'statusPost' => Http::response(['url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/statussen/9'], 201),
            'omschrijvingen' => [
                self::REQUESTED_TYPE => 'Verleend',
                self::OTHER_TYPE => 'Ingetrokken',
            ],
        ];
    }

    /**
     * A zaaksysteem whose answers the test sets per field. `resultaattype` is the
     * type of the resultaat the zaak has (null for none), `expand` whether the
     * zaak read expands its resultaat and status, `einddatum` and `statustype`
     * describe the current status. `resultaatAfterPost` is the resultaattype the
     * zaak has once a POST of a resultaat was answered (a race), and
     * `resultaatPost` and `statusPost` are the answers to those writes.
     * `zaakReadFails`, when set, makes every read of the zaak answer 503.
     */
    public static function fake(object $zgw): void
    {
        Http::fake(function (Request $request) use ($zgw) {
            $base = ZgwHttpFake::$baseUrl;
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/zaken/api/v1/zaken/1' && $request->method() === 'GET' && ($zgw->zaakReadFails ?? false)) {
                return Http::response(['detail' => 'unavailable'], 503);
            }

            if ($path === '/zaken/api/v1/zaken/1' && $request->method() === 'GET') {
                $resultaatUrl = $zgw->resultaattype !== null ? $base.'/zaken/api/v1/resultaten/1' : null;
                $expand = [];

                if ($zgw->expand) {
                    $expand['status'] = [
                        'url' => $base.'/zaken/api/v1/statussen/1',
                        'statustype' => $zgw->statustype,
                        '_expand' => ['statustype' => [
                            'url' => $zgw->statustype,
                            'omschrijving' => $zgw->statustype === self::EIND_STATUSTYPE ? 'Afgehandeld' : 'In behandeling',
                        ]],
                    ];

                    if ($zgw->resultaattype !== null) {
                        $expand['resultaat'] = [
                            'url' => $resultaatUrl,
                            'resultaattype' => $zgw->resultaattype,
                            '_expand' => ['resultaattype' => ['url' => $zgw->resultaattype, 'omschrijving' => $zgw->omschrijvingen[$zgw->resultaattype] ?? 'Onbekend']],
                        ];
                    }
                }

                return Http::response([
                    'url' => $base.'/zaken/api/v1/zaken/1',
                    'identificatie' => 'ZAAK-TEST-1',
                    'omschrijving' => 'Testzaak',
                    'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1',
                    'status' => $base.'/zaken/api/v1/statussen/1',
                    'startdatum' => '2026-01-01',
                    'registratiedatum' => '2026-01-01',
                    'einddatum' => $zgw->einddatum,
                    'resultaat' => $resultaatUrl,
                    'bronorganisatie' => '123456789',
                    '_expand' => $expand,
                ], 200);
            }

            if ($path === '/zaken/api/v1/resultaten/1' && $request->method() === 'GET') {
                return Http::response(['url' => $base.'/zaken/api/v1/resultaten/1', 'resultaattype' => $zgw->resultaattype], 200);
            }

            if ($path === '/zaken/api/v1/statussen/1' && $request->method() === 'GET') {
                return Http::response(['url' => $base.'/zaken/api/v1/statussen/1', 'statustype' => $zgw->statustype], 200);
            }

            if ($path === '/zaken/api/v1/resultaten' && $request->method() === 'POST') {
                if ($zgw->resultaatAfterPost !== null) {
                    $zgw->resultaattype = $zgw->resultaatAfterPost;
                }

                return $zgw->resultaatPost;
            }

            if ($path === '/zaken/api/v1/statussen' && $request->method() === 'POST') {
                return $zgw->statusPost;
            }

            if ($path === '/catalogi/api/v1/resultaattypen') {
                return Http::response(ZgwHttpFake::envelope([
                    ['url' => self::REQUESTED_TYPE, 'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1', 'omschrijving' => 'Verleend', 'omschrijvingGeneriek' => 'Afgehandeld', 'besluittypen' => []],
                    ['url' => self::OTHER_TYPE, 'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1', 'omschrijving' => 'Ingetrokken', 'omschrijvingGeneriek' => 'Ingetrokken', 'besluittypen' => []],
                ]), 200);
            }

            if (str_starts_with($path, '/catalogi/api/v1/resultaattypen/')) {
                $url = $base.$path;

                return Http::response(['url' => $url, 'omschrijving' => $zgw->omschrijvingen[$url] ?? 'Onbekend'], 200);
            }

            if ($path === '/catalogi/api/v1/statustypen') {
                return Http::response(ZgwHttpFake::envelope([
                    ['url' => self::OPEN_STATUSTYPE, 'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1', 'omschrijving' => 'In behandeling', 'volgnummer' => 2, 'isEindstatus' => false],
                    ['url' => self::EIND_STATUSTYPE, 'zaaktype' => $base.'/catalogi/api/v1/zaaktypen/1', 'omschrijving' => 'Afgehandeld', 'volgnummer' => 3, 'isEindstatus' => true],
                ]), 200);
            }

            return Http::response([], 200);
        });
    }
}
