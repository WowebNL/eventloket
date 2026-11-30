<?php

declare(strict_types=1);

use App\Support\Uploads\FormUploadFiles;

$directory = 'event-form-uploads/0b7f5e8a-1111-4222-8333-944455556666/';

test('a plain path inside the directory is inside', function () use ($directory) {
    expect(FormUploadFiles::isInside($directory.'01JABCDEF.pdf', $directory))->toBeTrue()
        ->and(FormUploadFiles::isInside($directory.'sub/01JABCDEF.pdf', $directory))->toBeTrue();
});

test('paths that are not plain relative paths inside the directory are refused', function (string $path) use ($directory) {
    expect(FormUploadFiles::isInside($path, $directory))->toBeFalse();
})->with([
    'other directory' => ['event-form-uploads/other/01JABCDEF.pdf'],
    'the directory itself' => [$directory],
    'climbing out' => [$directory.'../other/01JABCDEF.pdf'],
    'dot segment' => [$directory.'./01JABCDEF.pdf'],
    'empty segment' => [$directory.'sub//01JABCDEF.pdf'],
    'backslash' => [$directory.'sub\\01JABCDEF.pdf'],
    'control character' => [$directory."plan\x07.pdf"],
    'newline' => [$directory."plan\n.pdf"],
    'zero-width character' => [$directory."plan\u{200B}.pdf"],
    'invalid utf-8' => [$directory."plan\xC3.pdf"],
]);

test('no directory means nothing is inside', function () use ($directory) {
    expect(FormUploadFiles::isInside($directory.'01JABCDEF.pdf', null))->toBeFalse();
});
