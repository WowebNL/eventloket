<?php

declare(strict_types=1);

use App\ValueObjects\ZGW\Informatieobject;

/**
 * The Documenten API allows `inhoud` to be null: a document without a file, or
 * one whose file is still being uploaded in parts.
 */
function informatieobjectWithoutContent(): Informatieobject
{
    return new Informatieobject(...[
        'url' => 'https://example.com/documenten/api/v1/enkelvoudiginformatieobjecten/1',
        'uuid' => '1',
        'identificatie' => 'DOC-1',
        'bronorganisatie' => '123456789',
        'creatiedatum' => '2026-01-01',
        'titel' => 'Document without content',
        'vertrouwelijkheidaanduiding' => 'openbaar',
        'auteur' => 'Test',
        'status' => 'definitief',
        'formaat' => '',
        'taal' => 'dut',
        'versie' => 1,
        'bestandsnaam' => '',
        'inhoud' => null,
        'bestandsomvang' => null,
        'beschrijving' => '',
        'informatieobjecttype' => 'https://example.com/catalogi/api/v1/informatieobjecttypen/1',
        'locked' => false,
    ]);
}

test('a document without content can be built from an api response', function () {
    $document = informatieobjectWithoutContent();

    expect($document->inhoud)->toBeNull()
        ->and($document->toArray()['inhoud'])->toBeNull();
});

test('a document without content survives a round trip through toArray', function () {
    $document = informatieobjectWithoutContent();

    // Same round trip as used when a besluit is attached to its documents.
    $copy = new Informatieobject(...$document->toArray());

    expect($copy->inhoud)->toBeNull()
        ->and($copy->toArray())->toBe($document->toArray());
});
