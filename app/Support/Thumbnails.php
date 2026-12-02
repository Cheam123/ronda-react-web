<?php

namespace App\Support;

use App\Services\FormUploadService;
use Illuminate\Support\Str;

/**
 * Small previews of uploaded photos.
 *
 * The ronda-thumbnails Lambda (aws/lambda/thumbnails) writes a JPEG, at most
 * 480 px on its long side, to thumbs/<key> for each photo uploaded under the
 * folders below. Galleries load that and fall back to the full photo if it is
 * not there yet; opening a photo always loads the full one.
 *
 * Keep the folders and extensions in step with aws/lambda/thumbnails/keys.mjs.
 */
class Thumbnails
{
    /** Thumbnails sit at thumbs/<the original key>. */
    public const PREFIX = 'thumbs/';

    /** Photos the Lambda reads. GIF, BMP, SVG and HEIC keep their full image. */
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * The folders uploads land in: each upload model's getFilePathAttribute()
     * root (DocumentUpload: lead/ and task/, IfeReportDocumentUpload: ife/,
     * FormSubmissionDocumentUpload: form/).
     *
     * @return array<int, string>
     */
    public static function uploadPrefixes(): array
    {
        return ['lead/', 'task/', 'ife/', FormUploadService::ROOT . '/'];
    }

    public static function isImage(?string $name): bool
    {
        return in_array(strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /** Whether the Lambda makes a thumbnail for this object key. */
    public static function isThumbnailed(string $key): bool
    {
        return !str_starts_with($key, self::PREFIX)
            && Str::startsWith($key, self::uploadPrefixes())
            && self::isImage($key);
    }

    /** Where an object's thumbnail is stored. */
    public static function key(string $key): string
    {
        return self::PREFIX . ltrim($key, '/');
    }

    /**
     * The thumbnail's URL for an object key, or null when there is none to
     * load: not a photo, or no AWS_URL (local development, where uploads sit
     * on the local disk and no Lambda runs).
     */
    public static function url(string $key): ?string
    {
        $base = self::base();

        if ($base === '' || !self::isImage($key)) {
            return null;
        }

        return $base . '/' . self::key($key);
    }

    /**
     * The thumbnail's URL for a stored full URL, as a form answer keeps it
     * (FormSubmissionDocumentUpload::toAnswerValue()). Null unless the URL is
     * a photo under AWS_URL.
     */
    public static function urlForFile(?string $fileUrl): ?string
    {
        $base = self::base();

        if ($base === '' || !$fileUrl || !str_starts_with($fileUrl, $base . '/')) {
            return null;
        }

        $key = substr($fileUrl, strlen($base) + 1);

        return self::isThumbnailed($key) ? self::url($key) : null;
    }

    /**
     * A `file` answer's value with `thumb` beside each file's `file_path`.
     * Older answers stored as plain strings are left as they are.
     */
    public static function withAnswerThumbs(mixed $value): mixed
    {
        $add = fn ($file) => is_array($file) && is_string($file['file_path'] ?? null)
            ? $file + ['thumb' => self::urlForFile($file['file_path'])]
            : $file;

        if (!is_array($value)) {
            return $value;
        }

        return array_key_exists('file_path', $value) ? $add($value) : array_map($add, $value);
    }

    private static function base(): string
    {
        return rtrim((string) config('app.aws_s3_path'), '/');
    }
}
