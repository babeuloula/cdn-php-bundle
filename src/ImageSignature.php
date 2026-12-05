<?php

/**
 * @author      BaBeuloula <info@babeuloula.fr>
 * @copyright   Copyright (c) BaBeuloula
 * @license     MIT
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace BaBeuloula\CdnPhpBundle;

/**
 * Recognises the raster formats handled by the fallback from their first bytes (same check as cdn-php).
 *
 * ImageMagick picks its decoder from the content, not from the extension: a `.jpg` holding SVG, MVG or PostScript
 * would be decoded as such. Checking the signature first keeps every other format away from the image library.
 */
final class ImageSignature
{
    /** ISO BMFF brands of AVIF and HEIC/HEIF files */
    private const HEIF_BRANDS = ['avif', 'avis', 'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'];

    public static function isSupported(string $content): bool
    {
        return true === str_starts_with($content, "\xFF\xD8\xFF") // JPEG
            || true === str_starts_with($content, "\x89PNG\r\n\x1A\n") // PNG
            || true === str_starts_with($content, 'GIF87a')
            || true === str_starts_with($content, 'GIF89a')
            || ('RIFF' === substr($content, 0, 4) && 'WEBP' === substr($content, 8, 4))
            || ('ftyp' === substr($content, 4, 4) && true === \in_array(substr($content, 8, 4), self::HEIF_BRANDS, true));
    }

    public static function isSupportedFile(string $path): bool
    {
        $handle = true === is_file($path) ? fopen($path, 'r') : false;
        if (false === $handle) {
            return false;
        }

        try {
            return self::isSupported((string) fread($handle, 16));
        } finally {
            fclose($handle);
        }
    }
}
