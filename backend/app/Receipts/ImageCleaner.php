<?php

namespace App\Receipts;

use InvalidArgumentException;

/**
 * P6-04: every uploaded photo is checked and RE-SAVED as a clean copy before
 * anything else touches it.
 *
 *  1. Size: at most 5 MB.
 *  2. Real type: the first bytes must be a JPEG, PNG or WebP signature - the
 *     file name and the type the browser claims are ignored, so a renamed
 *     program or document is refused.
 *  3. Bomb check BEFORE decoding: width x height read from the header; a
 *     tiny file that would expand to gigabytes of pixels is refused.
 *  4. Clean copy: the image is decoded and only its pixels are written to a
 *     NEW JPEG. Everything else in the original is gone - GPS location and
 *     phone data (EXIF), embedded thumbnails, comments, and anything hidden
 *     after the image data. Very large photos are shrunk (longest side 2000 px).
 *
 * The original upload is never stored.
 */
final class ImageCleaner
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_SIDE = 2000;

    /** Refuse anything that would decode to more pixels than this (about 40 megapixels). */
    public const MAX_SOURCE_PIXELS = 40_000_000;

    public const MAX_SOURCE_SIDE = 12_000;

    /**
     * @return array{bytes: string, width: int, height: int, sha256: string, source_type: string}
     *
     * @throws InvalidArgumentException with a short, player-safe reason
     */
    public static function clean(string $data): array
    {
        $size = strlen($data);
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('The image must be smaller than 5 MB.');
        }

        $type = self::signature($data);
        if ($type === null) {
            throw new InvalidArgumentException('Only JPEG, PNG or WebP photos can be sent.');
        }

        $info = @getimagesizefromstring($data);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new InvalidArgumentException('This image could not be read.');
        }
        [$width, $height] = $info;
        $expected = ['jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP][$type];
        if ($info[2] !== $expected) {
            throw new InvalidArgumentException('This image could not be read.');
        }
        if ($width > self::MAX_SOURCE_SIDE || $height > self::MAX_SOURCE_SIDE || $width * $height > self::MAX_SOURCE_PIXELS) {
            throw new InvalidArgumentException('This image is too large.');
        }

        $source = @imagecreatefromstring($data);
        if ($source === false) {
            throw new InvalidArgumentException('This image could not be read.');
        }

        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        // A fresh canvas: only pixels are copied (transparent areas become white).
        $clean = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($clean, 0, 0, imagecolorallocate($clean, 255, 255, 255));
        imagecopyresampled($clean, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($source);

        ob_start();
        imagejpeg($clean, null, 88);
        $bytes = (string) ob_get_clean();
        imagedestroy($clean);

        return [
            'bytes' => $bytes,
            'width' => $newWidth,
            'height' => $newHeight,
            'sha256' => hash('sha256', $bytes),
            'source_type' => $type,
        ];
    }

    /** jpeg | png | webp from the file's own first bytes, or null. */
    public static function signature(string $data): ?string
    {
        return match (true) {
            str_starts_with($data, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($data, "\x89PNG\r\n\x1A\n") => 'png',
            strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }
}
