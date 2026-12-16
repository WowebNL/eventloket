<?php

use App\Support\Uploads\DocumentUploadType;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

beforeEach(function () {
    // Ensure the test uses the real configured allowlist.
    expect(config('app.document_file_types'))->toBeArray();
});

test('every configured mime type is on the allowlist, without wildcards', function () {
    $allowed = array_values((array) config('app.document_file_types', []));

    foreach ($allowed as $allowedMime) {
        expect(str_ends_with($allowedMime, '/*'))->toBeFalse("Wildcard {$allowedMime} must not be in app.document_file_types")
            ->and(DocumentUploadType::storedMimeTypeIsAllowed($allowedMime))->toBeTrue("Expected {$allowedMime} to be allowed");
    }
});

test('it rejects a comprehensive list of executable mime types', function () {
    $executableMimeTypes = DocumentUploadType::disallowedExecutableMimeTypes();

    // Hard safety: ensure we never accidentally allow these via configuration.
    $allowed = array_values((array) config('app.document_file_types', []));

    foreach ($executableMimeTypes as $mime) {
        expect(in_array($mime, $allowed, true))->toBeFalse("Executable MIME {$mime} must not be in app.document_file_types");

        $file = File::create('malware.bin', 1)->mimeType($mime);

        $validator = Validator::make(
            ['file' => $file],
            ['file' => [DocumentUploadType::fileUploadRule()]],
        );

        expect($validator->passes())
            ->toBeFalse("Expected executable MIME {$mime} to be rejected");
    }

    // Also reject overly-broad wildcards that would permit executables.
    $dangerousWildcards = DocumentUploadType::disallowedWildcards();

    foreach ($dangerousWildcards as $wildcard) {
        expect(in_array($wildcard, $allowed, true))
            ->toBeFalse("Wildcard {$wildcard} must not be in app.document_file_types");
    }
});

test('it allows eml even when reported as text/html, if it looks like an email', function () {
    $content = <<<'EML'
From: sender@example.com
To: receiver@example.com
Subject: Test email
Date: Tue, 1 Jan 2030 10:00:00 +0000
Message-ID: <test@example.com>
MIME-Version: 1.0
Content-Type: text/html; charset=UTF-8

<html><body><p>Hello</p></body></html>
EML;

    $file = File::createWithContent('mail.eml', $content)->mimeType('text/html');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeTrue();
});

test('it rejects eml with binary content (nul bytes)', function () {
    $content = "From: sender@example.com\n\0\nSubject: nope\n";

    $file = File::createWithContent('mail.eml', $content)->mimeType('text/plain');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeFalse();
});

test('it allows msg when it has the OLE magic bytes (even if mime is generic)', function () {
    $oleMagic = hex2bin('d0cf11e0a1b11ae1');
    $content = $oleMagic.str_repeat("\0", 32);

    $file = File::createWithContent('mail.msg', $content)->mimeType('application/octet-stream');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeTrue();
});

test('it allows a genuine gpx file even when detected as text/xml', function () {
    $content = <<<'GPX'
<?xml version="1.0" encoding="UTF-8"?>
<gpx version="1.1" creator="Test" xmlns="http://www.topografix.com/GPX/1/1">
  <trk><name>Route</name><trkseg>
    <trkpt lat="50.85" lon="5.69"></trkpt>
    <trkpt lat="50.86" lon="5.70"></trkpt>
  </trkseg></trk>
</gpx>
GPX;

    $file = File::createWithContent('route.gpx', $content)->mimeType('text/xml');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeTrue();
});

test('it rejects an arbitrary text/xml file that is renamed to .gpx', function () {
    $content = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<note><to>Tove</to><from>Jani</from><body>Not a route</body></note>
XML;

    $file = File::createWithContent('fake.gpx', $content)->mimeType('text/xml');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeFalse();
});

test('it still rejects plain xml files (text/xml is not broadly allowed)', function () {
    // Genuine GPX content, but without the .gpx extension the content gate is
    // not triggered and text/xml is not on the MIME allowlist.
    $content = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gpx xmlns="http://www.topografix.com/GPX/1/1"><trk></trk></gpx>
XML;

    $file = File::createWithContent('route.xml', $content)->mimeType('text/xml');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeFalse();
});

test('it rejects a gpx file that misses the topografix namespace', function () {
    $content = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<gpx version="1.1"><trk></trk></gpx>
XML;

    $file = File::createWithContent('route.gpx', $content)->mimeType('text/xml');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeFalse();
});

test('it rejects a gpx file with binary content (nul bytes)', function () {
    $content = "<?xml version=\"1.0\"?>\0<gpx xmlns=\"http://www.topografix.com/GPX/1/1\"></gpx>";

    $file = File::createWithContent('route.gpx', $content)->mimeType('text/xml');

    $validator = Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    );

    expect($validator->passes())->toBeFalse();
});

test('storedFileIsAllowed content-checks stored gpx files by extension', function () {
    $write = function (string $content): string {
        $path = tempnam(sys_get_temp_dir(), 'gpxtest');
        file_put_contents($path, $content);

        return $path;
    };

    $realGpx = $write(<<<'GPX'
<?xml version="1.0" encoding="UTF-8"?>
<gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><trk></trk></gpx>
GPX);
    $fakeGpx = $write('<?xml version="1.0"?><note><body>nope</body></note>');
    $realPdf = $write('%PDF-1.4');

    try {
        // The disk reports text/xml for both XML files; only genuine GPX passes.
        expect(DocumentUploadType::storedFileIsAllowed($realGpx, 'text/xml', 'route.gpx'))->toBeTrue()
            ->and(DocumentUploadType::storedFileIsAllowed($fakeGpx, 'text/xml', 'route.gpx'))->toBeFalse()
            // A .gpx name on non-XML content is still rejected by the content check.
            ->and(DocumentUploadType::storedFileIsAllowed($realPdf, 'application/pdf', 'route.gpx'))->toBeFalse()
            // Non-gpx extensions fall back to the MIME allowlist.
            ->and(DocumentUploadType::storedFileIsAllowed($realPdf, 'application/pdf', 'report.pdf'))->toBeTrue()
            ->and(DocumentUploadType::storedFileIsAllowed($realGpx, 'text/xml', 'route.xml'))->toBeFalse();
    } finally {
        @unlink($realGpx);
        @unlink($fakeGpx);
        @unlink($realPdf);
    }
});

test('determineFormaat maps .gpx to the canonical gpx mime type', function () {
    Storage::fake();
    config(['filesystems.default' => 'local']);

    $path = 'documents/route.gpx';
    Storage::put($path, '<?xml version="1.0"?><gpx xmlns="http://www.topografix.com/GPX/1/1"></gpx>');

    expect(DocumentUploadType::determineFormaat($path, 'route.gpx'))->toBe('application/gpx+xml');
});

test('determineFormaat prefers extension mapping over storage mime detection', function () {
    Storage::fake();
    config(['filesystems.default' => 'local']);

    $path = 'documents/mail.eml';
    Storage::put($path, "From: a@b.com\nSubject: x\n\nHi");

    // Even if storage MIME detection differs in some environments,
    // the mapping should win for .eml.
    $formaat = DocumentUploadType::determineFormaat($path, 'mail.eml');

    expect($formaat)->toBe('message/rfc822');
});

test('extensionForMimeType resolves standard and custom mime types', function () {
    expect(DocumentUploadType::extensionForMimeType('application/pdf'))->toBe('pdf')
        ->and(DocumentUploadType::extensionForMimeType('message/rfc822'))->toBe('eml')
        ->and(DocumentUploadType::extensionForMimeType('application/vnd.ms-outlook'))->toBe('msg')
        ->and(DocumentUploadType::extensionForMimeType('application/octet-stream-unknown'))->toBeNull()
        ->and(DocumentUploadType::extensionForMimeType(''))->toBeNull();
});

test('ensureFileNameHasExtension appends an extension only when missing', function () {
    expect(DocumentUploadType::ensureFileNameHasExtension('Vergunningaanvraag', 'application/pdf'))->toBe('Vergunningaanvraag.pdf')
        ->and(DocumentUploadType::ensureFileNameHasExtension('rapport.pdf', 'application/pdf'))->toBe('rapport.pdf')
        ->and(DocumentUploadType::ensureFileNameHasExtension('', 'application/pdf'))->toBe('document.pdf')
        ->and(DocumentUploadType::ensureFileNameHasExtension('naamloos', 'application/octet-stream-unknown'))->toBe('naamloos');
});

/**
 * A stored file with the given content, removed again after the test.
 */
function storedUploadFixture(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'uploadtest');
    file_put_contents($path, $content);
    storedUploadFixturePaths()->append($path);

    return $path;
}

/**
 * @return ArrayObject<int, string>
 */
function storedUploadFixturePaths(): ArrayObject
{
    static $paths = null;

    return $paths ??= new ArrayObject;
}

afterEach(function () {
    foreach (storedUploadFixturePaths() as $path) {
        @unlink($path);
    }

    storedUploadFixturePaths()->exchangeArray([]);
});

function harmlessSvg(): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="green"/></svg>';
}

function harmlessPdf(): string
{
    return "%PDF-1.4\n%%EOF\n";
}

function passesUploadRule(mixed $file): bool
{
    return Validator::make(
        ['file' => $file],
        ['file' => [DocumentUploadType::fileUploadRule()]],
    )->passes();
}

test('an svg upload is refused, also when it is named or reported as a raster image', function () {
    expect(passesUploadRule(File::createWithContent('tekening.svg', harmlessSvg())))->toBeFalse()
        ->and(passesUploadRule(File::createWithContent('tekening.svg', harmlessSvg())->mimeType('image/png')))->toBeFalse()
        ->and(passesUploadRule(File::createWithContent('tekening.png', harmlessSvg())->mimeType('image/png')))->toBeFalse();
});

test('a stored svg is refused', function () {
    $svg = storedUploadFixture(harmlessSvg());

    expect(DocumentUploadType::storedFileIsAllowed($svg, 'image/svg+xml', 'tekening.svg'))->toBeFalse()
        ->and(DocumentUploadType::storedFileIsAllowed($svg, 'image/png', 'tekening.png'))->toBeFalse();
});

test('the allowlist cannot be configured with svg, other active content or an image wildcard', function (string $mime) {
    expect(fn () => DocumentUploadType::assertConfigurationIsSafe(['application/pdf', $mime]))
        ->toThrow(LogicException::class);
})->with(['image/svg+xml', 'text/html', 'application/xhtml+xml', 'image/*']);

test('an upload whose extension does not fit its content is refused', function () {
    // The type a browser and the Documenten API take from the name would
    // differ from what the bytes are.
    expect(passesUploadRule(File::createWithContent('notulen.pdf', "plain words\n")->mimeType('text/plain')))->toBeFalse()
        ->and(passesUploadRule(File::createWithContent('script.php', "plain words\n")->mimeType('text/plain')))->toBeFalse()
        ->and(passesUploadRule(File::createWithContent('pagina.html', "plain words\n")->mimeType('text/plain')))->toBeFalse()
        ->and(passesUploadRule(File::createWithContent('foto.png', harmlessPdf())->mimeType('application/pdf')))->toBeFalse();
});

test('a stored file whose extension does not fit its content is refused', function () {
    $text = storedUploadFixture("plain words\n");

    // The disk falls back to the extension for generic text, so it reports
    // the type of the name; the content check looks at the bytes.
    expect(DocumentUploadType::storedFileIsAllowed($text, 'application/pdf', 'notulen.pdf'))->toBeFalse()
        ->and(DocumentUploadType::storedFileIsAllowed($text, 'text/plain', 'script.php'))->toBeFalse()
        ->and(DocumentUploadType::storedFileIsAllowed($text, 'text/plain', 'notitie.txt'))->toBeTrue();
});

test('pdf, raster images and plain text formats still pass when the content fits the extension', function () {
    $png = UploadedFile::fake()->image('foto.png', 4, 4);
    $jpeg = UploadedFile::fake()->image('foto.jpg', 4, 4);

    expect(passesUploadRule(File::createWithContent('rapport.pdf', harmlessPdf())))->toBeTrue()
        ->and(passesUploadRule($png))->toBeTrue()
        ->and(passesUploadRule($jpeg))->toBeTrue()
        ->and(passesUploadRule(File::createWithContent('notitie.txt', "plain words\n")))->toBeTrue()
        ->and(passesUploadRule(File::createWithContent('lijst.csv', "a,b\n1,2\n")))->toBeTrue()
        ->and(passesUploadRule(File::createWithContent('gebied.geojson', '{"type":"FeatureCollection","features":[]}')->mimeType('application/json')))->toBeTrue()
        ->and(passesUploadRule(File::createWithContent('plattegrond.dxf', "0\nSECTION\n2\nENTITIES\n0\nENDSEC\n0\nEOF\n")->mimeType('text/plain')))->toBeTrue()
        ->and(passesUploadRule(File::createWithContent('zonder-extensie', harmlessPdf())->mimeType('application/pdf')))->toBeTrue();

    $pdf = storedUploadFixture(harmlessPdf());
    $storedPng = storedUploadFixture((string) file_get_contents($png->getRealPath()));

    expect(DocumentUploadType::storedFileIsAllowed($pdf, 'application/pdf', 'rapport.pdf'))->toBeTrue()
        ->and(DocumentUploadType::storedFileIsAllowed($storedPng, 'image/png', 'foto.png'))->toBeTrue();
});

test('only pdf and raster images are viewable inline', function () {
    expect(DocumentUploadType::isInlineViewable('application/pdf'))->toBeTrue()
        ->and(DocumentUploadType::isInlineViewable('image/png'))->toBeTrue()
        ->and(DocumentUploadType::isInlineViewable('IMAGE/JPEG; charset=binary'))->toBeTrue()
        ->and(DocumentUploadType::isInlineViewable('image/gif'))->toBeTrue()
        ->and(DocumentUploadType::isInlineViewable('image/webp'))->toBeTrue()
        ->and(DocumentUploadType::isInlineViewable('image/svg+xml'))->toBeFalse()
        ->and(DocumentUploadType::isInlineViewable('text/plain'))->toBeFalse()
        ->and(DocumentUploadType::isInlineViewable('image/vnd.dwg'))->toBeFalse()
        ->and(DocumentUploadType::isInlineViewable('application/octet-stream'))->toBeFalse();
});

/**
 * Minimal but real files, one per format on the allowlist that is not plain
 * text by name: enough structure for content detection, nothing more. The
 * e-mails carry headers only, without any address.
 *
 * @return array<string, array{0: string, 1: string}> label => [file name, bytes]
 */
function minimalFormatFixtures(): array
{
    $image = imagecreatetruecolor(4, 4);
    $raster = [];

    foreach (['png' => 'imagepng', 'jpeg' => 'imagejpeg', 'gif' => 'imagegif', 'webp' => 'imagewebp'] as $format => $writer) {
        ob_start();
        $writer($image);
        $raster[$format] = (string) ob_get_clean();
    }

    $ooxmlParts = [
        '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
        '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
    ];
    $odfContent = '<?xml version="1.0"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"/>';
    $mail = "Subject: Overleg opbouw\r\nMessage-ID: <overleg-opbouw>\r\nDate: Mon, 14 Dec 2026 10:00:00 +0100\r\n\r\nTot morgen.\r\n";

    return [
        'pdf' => ['rapport.pdf', harmlessPdf()],
        'png' => ['foto.png', $raster['png']],
        'jpeg' => ['foto.jpg', $raster['jpeg']],
        'gif' => ['foto.gif', $raster['gif']],
        'webp' => ['foto.webp', $raster['webp']],
        'docx' => ['verslag.docx', minimalZip($ooxmlParts + ['word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>'])],
        'xlsx' => ['lijst.xlsx', minimalZip($ooxmlParts + ['xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>'])],
        'pptx' => ['presentatie.pptx', minimalZip($ooxmlParts + ['ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>'])],
        'odt' => ['verslag.odt', minimalZip(['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => $odfContent])],
        'ods' => ['lijst.ods', minimalZip(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => $odfContent])],
        'dwg' => ['tekening.dwg', 'AC1032'.str_repeat("\0", 122)],
        'ascii dxf' => ['tekening.dxf', "0\nSECTION\n2\nHEADER\n0\nENDSEC\n0\nEOF\n"],
        'csv' => ['lijst.csv', "naam;aantal\nhekken;12\n"],
        'geojson' => ['gebied.geojson', '{"type":"FeatureCollection","features":[]}'],
        'gpx' => ['route.gpx', (string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/gpx/route-two-tracks.gpx')],
        'eml, first header Received' => ['bericht.eml', "Received: by mail-relay; Mon, 14 Dec 2026 10:00:00 +0100\r\n".$mail],
        'eml, first header MIME-Version' => ['bericht.eml', "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n".$mail],
        'eml, first header X-Mozilla-Status' => ['bericht.eml', "X-Mozilla-Status: 0001\r\nX-Mozilla-Status2: 00000000\r\n".$mail],
        'emlx' => ['bericht.emlx', strlen($mail)."\n".$mail],
        'msg' => ['bericht.msg', hex2bin('d0cf11e0a1b11ae1').str_repeat("\0", 504)],
        // Variants of everyday files that the markup check must leave alone.
        'pdf, upper case extension' => ['RAPPORT.PDF', harmlessPdf()],
        'pdf without an extension' => ['rapport', harmlessPdf()],
        'png, upper case extension' => ['FOTO.PNG', $raster['png']],
        'jpeg, upper case .JPG' => ['FOTO.JPG', $raster['jpeg']],
        'jpeg, .jpeg and upper case' => ['FOTO.JPEG', $raster['jpeg']],
        'txt' => ['notitie.txt', "Opbouw vanaf 08:00, afbouw tot 23:00.\n"],
        'txt, upper case extension' => ['NOTITIE.TXT', "Opbouw vanaf 08:00.\n"],
        'txt, UTF-16 with byte order mark' => ['notitie.txt', "\xFF\xFE".mb_convert_encoding("Opbouw vanaf 08:00.\n", 'UTF-16LE', 'UTF-8')],
        'txt with angle brackets that are no markup' => ['notitie.txt', "Bezoekers <18 jaar onder begeleiding, aantal > 500.\n"],
        'csv with byte order mark' => ['lijst.csv', "\xEF\xBB\xBFnaam;aantal\nhekken;12\n"],
        'csv in windows-1252' => ['lijst.csv', "naam;aantal\ncaf\xE9tafels;4\n"],
        'csv, upper case extension' => ['LIJST.CSV', "naam;aantal\nhekken;12\n"],
        'csv with a less-than sign' => ['lijst.csv', "item;prijs\nmunten;<100\n"],
        'json' => ['gegevens.json', '{"bezoekers":500}'],
        'log' => ['verslag.log', "10:00 opbouw gestart\n"],
        'ascii dxf with entities' => ['plattegrond.dxf', "0\nSECTION\n2\nENTITIES\n0\nENDSEC\n0\nEOF\n"],
        // GIS exports often carry HTML in a description; JSON and GPX are not
        // rendered as a document, so that markup is no reason to refuse them.
        'geojson with an html description' => ['gebied.geojson', '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{"description":"<html><body><b>Podium</b></body></html>"},"geometry":{"type":"Point","coordinates":[5.1,52.1]}}]}'],
        'gpx with html in its description' => ['route.gpx', '<?xml version="1.0"?><gpx version="1.1" creator="voorbeeld" xmlns="http://www.topografix.com/GPX/1/1"><metadata><desc><![CDATA[<html><body><b>Startpunt</b></body></html>]]></desc></metadata></gpx>'],
        'gpx with an svg element' => ['route.gpx', '<?xml version="1.0"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><svg/></gpx>'],
    ];
}

/**
 * Files that are refused, by type, by a content that does not fit the name,
 * or because their text is markup. The markup is empty elements only.
 *
 * @return array<string, array{0: string, 1: string}> label => [file name, bytes]
 */
function refusedFormatFixtures(): array
{
    return [
        'svg' => ['tekening.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'],
        'tiff' => ['scan.tif', "II*\0\x08\0\0\0\0\0\0\0\0\0"],
        'heic' => ['foto.heic', "\0\0\0\x18ftypheic\0\0\0\0mif1heic"],
        'markdown' => ['notitie.md', "# Notitie\n\nOpbouw vanaf 08:00.\n"],
        'text under a pdf name' => ['notulen.pdf', "Notulen van het overleg.\n"],
        'svg after a comment as txt' => ['notitie.txt', "<!-- tekening -->\n<svg></svg>\n"],
        'svg after a byte order mark as txt' => ['notitie.txt', "\xEF\xBB\xBF<svg></svg>\n"],
        'svg after whitespace as csv' => ['lijst.csv', "\n\n   <svg></svg>\n"],
        'svg in UTF-16 as txt' => ['notitie.txt', "\xFF\xFE".mb_convert_encoding("<!-- tekening -->\n<svg></svg>\n", 'UTF-16LE', 'UTF-8')],
        'svg with a namespace prefix as xml' => ['tekening.xml', '<s:svg xmlns:s="http://www.w3.org/2000/svg"></s:svg>'],
        'html after a comment as txt' => ['pagina.txt', "<!-- pagina -->\n<html></html>\n"],
        'html after a comment as csv' => ['lijst.csv', "<!-- lijst -->\n<html></html>\n"],
        'xhtml namespace as xml' => ['pagina.xml', '<?xml version="1.0"?><page xmlns="http://www.w3.org/1999/xhtml"></page>'],
        'xml with an empty script element' => ['gegevens.xml', '<?xml version="1.0"?><data><script/></data>'],
        'xml with a style sheet instruction' => ['gegevens.xml', '<?xml version="1.0"?><?xml-stylesheet href="opmaak.xsl" type="text/xsl"?><data/>'],
        'svg after more than 16 KB of padding as xml' => ['tekening.xml', str_repeat("opvulling\n", 1800).'<svg></svg>'],
        'plain text as xml' => ['gegevens.xml', "Geen opmaak, alleen tekst.\n"],
    ];
}

/**
 * @param  array<string, string>  $entries  in the order they are written
 */
function minimalZip(array $entries): string
{
    $path = storedUploadFixture('');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);

        // An OpenDocument package starts with an uncompressed mimetype entry.
        if ($name === 'mimetype') {
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
    }

    $zip->close();

    return (string) file_get_contents($path);
}

test('a format on the allowlist passes the check at upload and the check on the stored file alike', function (string $fileName, string $bytes) {
    Storage::fake('local');
    $stored = 'uploads/'.$fileName;
    Storage::disk('local')->put($stored, $bytes);
    $absolutePath = Storage::disk('local')->path($stored);

    expect(passesUploadRule(new UploadedFile($absolutePath, $fileName, null, null, true)))->toBeTrue("{$fileName} is refused at upload")
        ->and(DocumentUploadType::storedFileIsAllowed($absolutePath, (string) Storage::disk('local')->mimeType($stored), $fileName))->toBeTrue("{$fileName} is refused on disk")
        ->and(DocumentUploadType::storedUploadIsAllowed($stored, $fileName, 'local'))->toBeTrue("{$fileName} is refused as a stored upload");
})->with(minimalFormatFixtures(...));

test('a refused file is refused at upload and on the stored file alike', function (string $fileName, string $bytes) {
    Storage::fake('local');
    $stored = 'uploads/'.$fileName;
    Storage::disk('local')->put($stored, $bytes);
    $absolutePath = Storage::disk('local')->path($stored);

    expect(passesUploadRule(new UploadedFile($absolutePath, $fileName, null, null, true)))->toBeFalse("{$fileName} is accepted at upload")
        ->and(DocumentUploadType::storedFileIsAllowed($absolutePath, (string) Storage::disk('local')->mimeType($stored), $fileName))->toBeFalse("{$fileName} is accepted on disk")
        ->and(DocumentUploadType::storedUploadIsAllowed($stored, $fileName, 'local'))->toBeFalse("{$fileName} is accepted as a stored upload");
})->with(refusedFormatFixtures(...));
