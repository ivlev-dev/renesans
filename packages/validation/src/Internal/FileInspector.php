<?php

declare(strict_types=1);

namespace Renesans\Validation\Internal;

use Psr\Http\Message\UploadedFileInterface;
use SplFileInfo;
use Throwable;

final class FileInspector
{
    /** @var list<string> */
    private const IMAGE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'tif', 'tiff', 'avif', 'heic', 'heif', 'ico',
    ];

    /** @var array<string, string> */
    private const MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'svg' => 'image/svg+xml',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'avif' => 'image/avif',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
        'ico' => 'image/x-icon',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'json' => 'application/json',
        'xml' => 'application/xml',
        'zip' => 'application/zip',
        'gz' => 'application/gzip',
        'tar' => 'application/x-tar',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * @return array{ready: bool, size: int|null, filename: string|null, extension: string|null, mime: string|null}|null
     */
    public static function inspect(mixed $value): ?array
    {
        if ($value instanceof UploadedFileInterface) {
            return self::inspectUploadedFile($value);
        }

        if ($value instanceof SplFileInfo) {
            $path = $value->getPathname();

            return self::inspectPath($path);
        }

        if (is_string($value)) {
            return self::inspectPath($value);
        }

        return null;
    }

    /**
     * @param array{ready: bool, size: int|null, filename: string|null, extension: string|null, mime: string|null} $info
     */
    public static function isReady(array $info): bool
    {
        return $info['ready'];
    }

    /**
     * @param array{ready: bool, size: int|null, filename: string|null, extension: string|null, mime: string|null} $info
     */
    public static function isImage(array $info): bool
    {
        if (!$info['ready']) {
            return false;
        }

        if ($info['mime'] !== null) {
            return str_starts_with($info['mime'], 'image/');
        }

        return $info['extension'] !== null && in_array($info['extension'], self::IMAGE_EXTENSIONS, true);
    }

    /**
     * @param array{ready: bool, size: int|null, filename: string|null, extension: string|null, mime: string|null} $info
     * @param array<int, string> $allowedExtensions
     */
    public static function matchesMimes(array $info, array $allowedExtensions): bool
    {
        if (!$info['ready']) {
            return false;
        }

        foreach ($allowedExtensions as $candidate) {
            $normalized = strtolower(trim($candidate));
            if ($normalized === '') {
                continue;
            }

            if (str_starts_with($normalized, '.')) {
                $normalized = substr($normalized, 1);
            }

            if (str_contains($normalized, '/')) {
                if ($info['mime'] === null) {
                    continue;
                }

                if (str_ends_with($normalized, '/*')) {
                    if (str_starts_with($info['mime'], substr($normalized, 0, -1))) {
                        return true;
                    }

                    continue;
                }

                if ($info['mime'] === $normalized) {
                    return true;
                }

                continue;
            }

            if ($info['mime'] !== null) {
                $expected = self::MIME_BY_EXTENSION[$normalized] ?? null;
                if ($expected !== null) {
                    if ($info['extension'] === $normalized && $info['mime'] === $expected) {
                        return true;
                    }

                    continue;
                }
            }

            if ($info['extension'] !== null && $info['extension'] === $normalized) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{ready: bool, size: int|null, filename: string|null, extension: string|null, mime: string|null}
     */
    private static function inspectUploadedFile(UploadedFileInterface $file): array
    {
        $error = $file->getError();
        $ready = $error === UPLOAD_ERR_OK;
        $filename = $file->getClientFilename();
        $extension = self::extensionOf($filename);
        $size = $file->getSize();
        $mime = null;

        if ($ready) {
            $sample = self::readSample($file);
            if ($sample !== null && $sample !== '') {
                $mime = self::detectMimeFromBuffer($sample);
            }

            if ($size === null) {
                $size = self::streamSize($file);
            }

            if ($mime === null) {
                $mime = self::MIME_BY_EXTENSION[$extension ?? ''] ?? null;
            }

            if ($mime === null) {
                $clientMediaType = $file->getClientMediaType();
                if ($clientMediaType !== null && $clientMediaType !== '') {
                    $mime = strtolower(trim($clientMediaType));
                }
            }
        }

        return [
            'ready' => $ready,
            'size' => $size,
            'filename' => $filename,
            'extension' => $extension,
            'mime' => $mime,
        ];
    }

    /**
     * @return array{ready: bool, size: int|null, filename: string|null, extension: string|null, mime: string|null}|null
     */
    private static function inspectPath(string $path): ?array
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return null;
        }

        $filename = basename($path);
        $extension = self::extensionOf($filename);
        $size = filesize($path);
        $mime = self::detectMimeFromFile($path) ?? self::MIME_BY_EXTENSION[$extension ?? ''] ?? null;

        return [
            'ready' => true,
            'size' => $size === false ? null : $size,
            'filename' => $filename,
            'extension' => $extension,
            'mime' => $mime,
        ];
    }

    private static function readSample(UploadedFileInterface $file): ?string
    {
        try {
            $stream = $file->getStream();
            if (!$stream->isReadable()) {
                return null;
            }

            if (!$stream->isSeekable()) {
                return null;
            }

            $position = $stream->tell();
            $sample = $stream->read(8192);
            $stream->seek($position);

            return $sample;
        } catch (Throwable) {
            return null;
        }
    }

    private static function streamSize(UploadedFileInterface $file): ?int
    {
        try {
            $size = $file->getStream()->getSize();

            return is_int($size) ? $size : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function extensionOf(?string $filename): ?string
    {
        if ($filename === null || $filename === '') {
            return null;
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        return $extension === '' ? null : strtolower($extension);
    }

    private static function detectMimeFromBuffer(string $buffer): ?string
    {
        if (!function_exists('finfo_open')) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }

        $detected = finfo_buffer($finfo, $buffer);

        return is_string($detected) && $detected !== '' ? strtolower($detected) : null;
    }

    private static function detectMimeFromFile(string $path): ?string
    {
        if (!function_exists('finfo_open')) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }

        $detected = finfo_file($finfo, $path);

        return is_string($detected) && $detected !== '' ? strtolower($detected) : null;
    }
}
