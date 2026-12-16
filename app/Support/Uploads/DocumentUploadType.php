<?php

namespace App\Support\Uploads;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\MimeTypes;

final class DocumentUploadType
{
    /**
     * The directory the document upload fields store their files in.
     */
    public const STORED_UPLOAD_DIRECTORY = 'documents';

    /**
     * The only types a stored document may be shown as in the browser. Every
     * other type is served as a download.
     *
     * @var list<string>
     */
    public const INLINE_VIEWABLE_MIME_TYPES = [
        'application/pdf',
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
    ];

    /**
     * Allowlisted types whose files are plain text. Content detection reports
     * such files as generic text when it knows no signature for the format
     * (CSV, ASCII DXF) or as plain JSON (GeoJSON), so that detection fits an
     * extension that stands for one of these types.
     *
     * @var list<string>
     */
    private const TEXT_BASED_MIME_TYPES = [
        'text/plain',
        'text/csv',
        'application/json',
        'application/geo+json',
        'application/gpx+xml',
        'application/vnd.google-earth.kml+xml',
        'image/vnd.dxf',
        'application/dxf',
        'application/x-dxf',
    ];

    /**
     * Generic types that content detection gives for text it cannot name more
     * precisely.
     *
     * @var list<string>
     */
    private const JSON_MIME_TYPES = [
        'application/json',
        'application/geo+json',
    ];

    private const GENERIC_TEXT_DETECTIONS = [
        'text/plain',
        'application/json',
    ];

    /**
     * MIME types that should never be accepted as document uploads.
     * This is intentionally conservative and focuses on common executable/script formats.
     *
     * @return array<int, string>
     */
    public static function disallowedExecutableMimeTypes(): array
    {
        return [
            // PHP
            'application/x-php',
            'application/php',
            'application/x-httpd-php',
            'application/x-httpd-php-source',
            'text/x-php',
            'text/php',

            // Python
            'text/x-python',
            'application/x-python-code',

            // Shell / scripts
            'application/x-sh',
            'application/x-shellscript',
            'text/x-shellscript',
            'text/x-sh',
            'application/x-bash',
            'application/x-csh',
            'application/x-tcsh',

            // Perl / Ruby
            'text/x-perl',
            'application/x-perl',
            'text/x-ruby',
            'application/x-ruby',

            // Node / JS
            'application/javascript',
            'text/javascript',
            'application/x-javascript',

            // Windows binaries / installers
            'application/x-msdownload',
            'application/x-msdos-program',
            'application/x-dosexec',
            'application/vnd.microsoft.portable-executable',
            'application/x-ms-installer',
            'application/x-bat',
            'application/x-msi',

            // ELF / macOS binaries (commonly reported)
            'application/x-executable',
            'application/x-pie-executable',
            'application/x-mach-binary',

            // Java archives
            'application/java-archive',
            'application/x-java-archive',
            'application/x-jar',

            // Generic executable labels
            'application/x-binary',
            'application/x-object',
        ];
    }

    /**
     * Wildcards that should never be used for uploads.
     *
     * @return array<int, string>
     */
    public static function disallowedWildcards(): array
    {
        return [
            'application/*',
            'text/*',
            'image/*',
        ];
    }

    /**
     * Types that a browser treats as an active document (markup that can run
     * script), so they are never accepted as uploads, whatever the extension.
     *
     * @return array<int, string>
     */
    public static function disallowedActiveContentMimeTypes(): array
    {
        return [
            'image/svg+xml',
            'text/html',
            'application/xhtml+xml',
        ];
    }

    /**
     * Fail-fast if the configured upload allowlist contains dangerous entries.
     *
     * @param  array<int, string>  $allowedMimeTypes
     */
    public static function assertConfigurationIsSafe(array $allowedMimeTypes): void
    {
        foreach (self::disallowedWildcards() as $wildcard) {
            if (in_array($wildcard, $allowedMimeTypes, true)) {
                throw new \LogicException("Unsafe upload configuration: [{$wildcard}] is not allowed in app.document_file_types.");
            }
        }

        foreach (self::disallowedExecutableMimeTypes() as $mime) {
            if (in_array($mime, $allowedMimeTypes, true)) {
                throw new \LogicException("Unsafe upload configuration: executable MIME type [{$mime}] is not allowed in app.document_file_types.");
            }
        }

        foreach (self::disallowedActiveContentMimeTypes() as $mime) {
            if (in_array($mime, $allowedMimeTypes, true)) {
                throw new \LogicException("Unsafe upload configuration: active content MIME type [{$mime}] is not allowed in app.document_file_types.");
            }
        }
    }

    /**
     * @param  array<int, string>  $allowedMimeTypes
     */
    public static function isAllowed(UploadedFile $file, array $allowedMimeTypes): bool
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        // For formats whose safety cannot be established from the (spoofable)
        // MIME type alone, enforce content / magic validation regardless of the
        // reported MIME type. This avoids accepting arbitrary content disguised
        // with a safe MIME type, and lets us accept GPX (an XML dialect that is
        // commonly detected as the deliberately-not-allowlisted text/xml)
        // without opening up arbitrary XML.
        $formatCheck = self::formatContentCheck($extension, (string) $file->getRealPath());

        if ($formatCheck !== null) {
            return $formatCheck;
        }

        $mimeType = $file->getMimeType();

        if (! is_string($mimeType) || ! self::mimeTypeIsAllowed($mimeType, $allowedMimeTypes)) {
            return false;
        }

        return self::contentFitsExtension((string) $file->getRealPath(), $extension, $allowedMimeTypes);
    }

    /**
     * Validate the MIME type of an already stored file (as detected by the
     * disk) against the configured allowlist.
     *
     * Meant for flows that no longer have an `UploadedFile`, such as a queued
     * job that sends a stored attachment to the Documenten API and never saw
     * the upload validation of a form request.
     */
    public static function storedMimeTypeIsAllowed(string $mimeType): bool
    {
        $allowedMimeTypes = array_values((array) config('app.document_file_types', []));
        self::assertConfigurationIsSafe($allowedMimeTypes);

        return self::mimeTypeIsAllowed($mimeType, $allowedMimeTypes);
    }

    /**
     * Content-aware allowlist check for files that already live on disk.
     *
     * Mirrors {@see isAllowed()}: e-mail (eml, emlx, msg) and GPX get the
     * same content check as at upload (see {@see formatContentCheck()}), so a
     * file accepted at upload is accepted here as well. Every other file needs a detected MIME
     * type on the allowlist, and content that fits the extension of the
     * original name (or of the stored path when the name has none), just like
     * at upload.
     *
     * @param  string  $absolutePath  Absolute filesystem path to the stored file.
     * @param  string  $detectedMimeType  MIME type as detected by the storage disk.
     */
    public static function storedFileIsAllowed(string $absolutePath, string $detectedMimeType, ?string $originalFileName = null): bool
    {
        $extension = strtolower(pathinfo((string) $originalFileName, PATHINFO_EXTENSION));

        if ($extension === '') {
            $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        }

        $formatCheck = self::formatContentCheck($extension, $absolutePath);

        if ($formatCheck !== null) {
            return $formatCheck;
        }

        if (! self::storedMimeTypeIsAllowed($detectedMimeType)) {
            return false;
        }

        // The disk falls back to the extension when it finds generic text, so
        // its answer alone does not show what the bytes are.
        return self::contentFitsExtension($absolutePath, $extension, array_values((array) config('app.document_file_types', [])));
    }

    /**
     * {@see storedFileIsAllowed()} for a file on a storage disk (the default
     * disk when none is named), with the MIME type as that disk detects it.
     */
    public static function storedUploadIsAllowed(string $path, ?string $originalFileName = null, ?string $diskName = null): bool
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($diskName);

        return self::storedFileIsAllowed($disk->path($path), (string) $disk->mimeType($path), $originalFileName);
    }

    /**
     * The second check on a stored upload before it is sent anywhere: a file
     * that is not allowed is removed and reported as a validation error on
     * the upload field.
     *
     * @throws ValidationException
     */
    public static function ensureStoredUploadIsAllowed(string $path, ?string $originalFileName, string $errorKey): void
    {
        if (self::storedUploadIsAllowed($path, $originalFileName)) {
            return;
        }

        Storage::delete($path);

        throw ValidationException::withMessages([
            $errorKey => __('Bestandstype niet toegestaan.'),
        ]);
    }

    /**
     * Whether a stored document may be shown in the browser rather than
     * downloaded.
     */
    public static function isInlineViewable(string $mimeType): bool
    {
        $mimeType = strtolower(trim(explode(';', $mimeType, 2)[0]));

        return in_array($mimeType, self::INLINE_VIEWABLE_MIME_TYPES, true);
    }

    /**
     * Whether the bytes of a file are of an allowlisted type that its
     * extension stands for.
     *
     * The type comes from the content, as at upload, never from the name. A
     * file without an extension has no name to contradict its content, so
     * only the allowlist applies to it.
     *
     * @param  array<int, string>  $allowedMimeTypes
     */
    private static function contentFitsExtension(string $absolutePath, string $extension, array $allowedMimeTypes): bool
    {
        $contentType = self::detectContentType($absolutePath);

        if ($contentType === null || ! self::mimeTypeIsAllowed($contentType, $allowedMimeTypes)) {
            return false;
        }

        $extension = strtolower($extension);
        $extensionTypes = $extension === '' ? [] : self::mimeTypesForExtension($extension);

        if ($extension !== '') {
            $fits = in_array($contentType, $extensionTypes, true)
                || (in_array($contentType, self::GENERIC_TEXT_DETECTIONS, true)
                    && array_intersect($extensionTypes, self::TEXT_BASED_MIME_TYPES) !== []);

            if (! $fits) {
                return false;
            }
        }

        // Text passes under a text name, so markup that content detection
        // does not name as such has to be refused by looking at it. JSON is
        // left alone: no browser renders it as a document, and GeoJSON from
        // GIS software often carries HTML in its properties.
        $isJson = in_array($contentType, self::JSON_MIME_TYPES, true)
            || array_intersect($extensionTypes, self::JSON_MIME_TYPES) !== [];

        return $isJson || ! (self::isTextContentType($contentType) && self::containsMarkup($absolutePath));
    }

    private static function isTextContentType(string $contentType): bool
    {
        return str_starts_with($contentType, 'text/')
            || $contentType === 'application/xml'
            || in_array($contentType, self::TEXT_BASED_MIME_TYPES, true);
    }

    /**
     * Whether the leading bytes of a text file hold markup a browser could
     * render as a document: an SVG, HTML or XHTML element or namespace, a
     * script element, a style sheet instruction or an entity declaration.
     *
     * The bytes are searched as a whole, so a comment, a byte order mark or
     * whitespace in front of the markup does not hide it. UTF-16 text with a
     * byte order mark is read as UTF-8 first.
     */
    private static function containsMarkup(string $path): bool
    {
        $handle = $path === '' ? false : @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = @fread($handle, 16384);
        @fclose($handle);

        if (! is_string($head) || $head === '') {
            return false;
        }

        if (str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($head, 2), 'UTF-8', str_starts_with($head, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            $head = is_string($converted) ? $converted : $head;
        }

        return preg_match(
            '~<(?:[a-z0-9_.-]+:)?(?:svg|html|script)\b|<\?xml-stylesheet\b|<!ENTITY\b|<!DOCTYPE\s+(?:html|svg)\b|www\.w3\.org/(?:2000/svg|1999/xhtml)~i',
            $head,
        ) === 1;
    }

    private static function detectContentType(string $absolutePath): ?string
    {
        if ($absolutePath === '' || ! is_file($absolutePath)) {
            return null;
        }

        try {
            $type = MimeTypes::getDefault()->guessMimeType($absolutePath);
        } catch (\Throwable) {
            return null;
        }

        return is_string($type) && $type !== '' ? strtolower($type) : null;
    }

    /**
     * The MIME types an extension stands for: the application's own mapping
     * plus the standard ones.
     *
     * @return list<string>
     */
    private static function mimeTypesForExtension(string $extension): array
    {
        $types = MimeTypes::getDefault()->getMimeTypes($extension);

        $map = config('app.document_mime_type_mappings', []);

        if (is_array($map) && is_string($map[$extension] ?? null)) {
            $types[] = $map[$extension];
        }

        return array_values(array_unique(array_map('strtolower', $types)));
    }

    /**
     * @param  array<int, string>  $allowedMimeTypes
     */
    private static function mimeTypeIsAllowed(string $mimeType, array $allowedMimeTypes): bool
    {
        foreach ($allowedMimeTypes as $allowed) {
            if (! is_string($allowed) || $allowed === '') {
                continue;
            }

            if ($mimeType === $allowed) {
                return true;
            }

            if (str_ends_with($allowed, '/*')) {
                $prefix = substr($allowed, 0, -1); // keep trailing '/'

                if (str_starts_with($mimeType, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Validation rule suitable for Filament FileUpload and plain Laravel validators.
     *
     * Returns a named ValidationRule instance so that var_export() can reconstruct
     * it via __set_state(), making it compatible with `php artisan config:cache`.
     */
    public static function fileUploadRule(): DocumentUploadRule
    {
        return new DocumentUploadRule;
    }

    /**
     * Whether the value names a file stored by a document upload field: a
     * string path inside the upload directory that does not climb out of it.
     */
    public static function isStoredUploadPath(mixed $path): bool
    {
        return is_string($path)
            && str_starts_with($path, self::STORED_UPLOAD_DIRECTORY.'/')
            && ! str_contains($path, '..');
    }

    /**
     * The stored upload paths from a submitted upload field, or a validation
     * error on that field when it holds no path or any value that is not a
     * stored upload. Nothing may be read, sent or deleted for such a value.
     *
     * @param  array<array-key, mixed>  $paths
     * @return array<int, string>
     *
     * @throws ValidationException
     */
    public static function ensureStoredUploadPaths(array $paths, string $errorKey): array
    {
        $paths = array_values($paths);
        $invalid = array_filter($paths, fn (mixed $path): bool => ! self::isStoredUploadPath($path));

        if ($paths === [] || $invalid !== []) {
            throw ValidationException::withMessages([
                $errorKey => __('validation.uploaded', ['attribute' => __('File')]),
            ]);
        }

        return $paths;
    }

    /**
     * Determines the MIME type to send to external APIs (e.g. OpenZaak) based on the original filename.
     * Falls back to storage MIME detection when no mapping exists.
     */
    public static function determineFormaat(string $storedPath, ?string $originalFileName = null): string
    {
        $fileName = (string) ($originalFileName ?? '');
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        $map = config('app.document_mime_type_mappings', []);

        if ($extension !== '' && is_array($map) && array_key_exists($extension, $map)) {
            return (string) $map[$extension];
        }

        return (string) Storage::mimeType($storedPath);
    }

    /**
     * Derives a file extension (without leading dot) for a given MIME type.
     *
     * Prefers the application's own ext => mime mappings so that custom types
     * (e.g. message/rfc822 => eml, application/vnd.ms-outlook => msg) round-trip
     * correctly, then falls back to Symfony's MIME database for standard types.
     */
    public static function extensionForMimeType(string $mimeType): ?string
    {
        $mimeType = strtolower(trim($mimeType));

        if ($mimeType === '') {
            return null;
        }

        $map = config('app.document_mime_type_mappings', []);

        if (is_array($map)) {
            foreach ($map as $extension => $mappedMime) {
                if (is_string($mappedMime) && strtolower($mappedMime) === $mimeType) {
                    return (string) $extension;
                }
            }
        }

        $extensions = MimeTypes::getDefault()->getExtensions($mimeType);

        return $extensions[0] ?? null;
    }

    /**
     * Ensures a filename carries an extension, deriving one from the MIME type
     * when it is missing. Filenames that already have an extension are returned
     * unchanged; an empty filename falls back to "document".
     */
    public static function ensureFileNameHasExtension(string $fileName, string $mimeType): string
    {
        $fileName = trim($fileName);

        if ($fileName === '') {
            $fileName = 'document';
        }

        if (pathinfo($fileName, PATHINFO_EXTENSION) !== '') {
            return $fileName;
        }

        $extension = self::extensionForMimeType($mimeType);

        if ($extension === null || $extension === '') {
            return $fileName;
        }

        return $fileName.'.'.$extension;
    }

    /**
     * The content check for formats whose safety cannot be established from
     * a detected MIME type alone, or null for any other extension.
     *
     * E-mail is plain text that libmagic only recognises by some first header
     * lines, and GPX is XML that is commonly detected as the deliberately
     * not allowlisted text/xml. For these the bytes are checked directly,
     * regardless of the detected type, at upload and on a stored file alike.
     */
    private static function formatContentCheck(string $extension, string $path): ?bool
    {
        return match ($extension) {
            'eml', 'emlx' => self::looksLikeRfc822Email($path),
            'msg' => self::looksLikeOutlookMsg($path),
            'gpx' => self::looksLikeGpx($path),
            default => null,
        };
    }

    /**
     * Confirms that a file is a genuine GPX document by inspecting its leading
     * bytes.
     *
     * This is a check over the start of the file, not over the whole of it:
     * every condition below is evaluated against the first chunk only.
     *
     * GPX is an XML dialect, so we require an XML prologue, the <gpx> root
     * element and the mandatory Topografix GPX namespace. Requiring all three
     * means a plain text/xml file (which we intentionally keep off the
     * allowlist) cannot pass by accident, while every schema-valid GPX export
     * does.
     *
     * Public so that anything else reading a GPX document can apply the exact
     * same check first, and can never be more permissive than the upload rule.
     */
    public static function looksLikeGpx(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = @fread($handle, 16384);
        @fclose($handle);

        if (! is_string($head) || $head === '') {
            return false;
        }

        // Reject binary files (NUL bytes) masquerading as XML.
        if (str_contains($head, "\0")) {
            return false;
        }

        // Strip an optional UTF-8 BOM before inspecting the document prologue.
        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            $head = substr($head, 3);
        }

        // The document must open with the XML declaration or directly with the
        // <gpx> root element.
        $prologue = ltrim($head);

        if (preg_match('/^<\?xml\b/i', $prologue) !== 1 && preg_match('/^<gpx\b/i', $prologue) !== 1) {
            return false;
        }

        // Never accept documents that declare a DOCTYPE: real GPX files carry
        // none. Note that this, like every check in this method, only sees the
        // leading bytes read above, so it says nothing about the rest of the
        // file. Anything that goes on to parse the document has to refuse a
        // declaration itself.
        if (preg_match('/<!DOCTYPE/i', $head) === 1) {
            return false;
        }

        // Require both the <gpx> root element and the official Topografix GPX
        // namespace (used by GPX 1.0 and 1.1). Both are mandated by the schema.
        return preg_match('/<gpx\b/i', $head) === 1
            && preg_match('#https?://www\.topografix\.com/GPX#i', $head) === 1;
    }

    private static function looksLikeRfc822Email(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $head = @fread($handle, 16384);
        @fclose($handle);

        if (! is_string($head) || $head === '') {
            return false;
        }

        // Reject binary files (NUL bytes) masquerading as text.
        if (str_contains($head, "\0")) {
            return false;
        }

        // EMLX starts with a length header line, then the RFC822 message.
        // Look for common RFC822 header fields within the first chunk.
        return (bool) preg_match('/\r?\n(?:from|to|cc|bcc|subject|date|message-id|mime-version):/i', "\n".$head);
    }

    private static function looksLikeOutlookMsg(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $magic = @fread($handle, 8);
        @fclose($handle);

        if (! is_string($magic) || strlen($magic) !== 8) {
            return false;
        }

        // OLE Compound File header (used by Outlook .msg).
        return bin2hex($magic) === 'd0cf11e0a1b11ae1';
    }
}
