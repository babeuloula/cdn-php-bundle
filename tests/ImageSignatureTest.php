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

namespace BaBeuloula\CdnPhpBundle\Tests;

use BaBeuloula\CdnPhpBundle\ImageSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageSignatureTest extends TestCase
{
    /** @return \Generator<string, array{string, bool}> */
    public static function contentProvider(): \Generator
    {
        yield 'jpeg' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF", true];
        yield 'png' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR", true];
        yield 'gif87a' => ['GIF87a...', true];
        yield 'gif89a' => ['GIF89a...', true];
        yield 'webp' => ["RIFF\x24\x00\x00\x00WEBPVP8 ", true];
        yield 'avif' => ["\x00\x00\x00\x1CftypavifX", true];
        yield 'heic' => ["\x00\x00\x00\x18ftypheicX", true];
        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"></svg>', false];
        yield 'mvg' => ["push graphic-context\nviewbox 0 0 1 1", false];
        yield 'postscript' => ['%!PS-Adobe-3.0', false];
        yield 'riff not webp' => ["RIFF\x24\x00\x00\x00WAVEfmt ", false];
        yield 'mp4' => ["\x00\x00\x00\x18ftypisom", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('contentProvider')]
    public function testCanRecognizeSupportedImages(string $content, bool $expected): void
    {
        static::assertSame($expected, ImageSignature::isSupported($content));
    }

    public function testCanCheckAFile(): void
    {
        static::assertTrue(ImageSignature::isSupportedFile(__DIR__ . '/Fixtures/test.png'));
        static::assertFalse(ImageSignature::isSupportedFile(__DIR__ . '/Fixtures/missing.png'));
        static::assertFalse(ImageSignature::isSupportedFile(__DIR__ . '/Fixtures'));
    }
}
