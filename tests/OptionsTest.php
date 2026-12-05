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

use BaBeuloula\CdnPhpBundle\Options;
use PHPUnit\Framework\TestCase;

final class OptionsTest extends TestCase
{
    public function testToArrayEmpty(): void
    {
        static::assertSame([], (new Options())->toArray());
    }

    public function testToArrayWithDimensions(): void
    {
        $result = (new Options(200, 100))->toArray();
        static::assertSame(['w' => 200, 'h' => 100], $result);
    }

    public function testToArrayExcludesNullValues(): void
    {
        $result = (new Options(width: 200))->toArray();
        static::assertArrayHasKey('w', $result);
        static::assertArrayNotHasKey('h', $result);
    }

    public function testToArrayWithWatermarkIncludesWatermarkKeys(): void
    {
        $result = (new Options(watermarkUrl: 'http://example.com/wm.png'))->toArray();
        static::assertArrayHasKey('wu', $result);
        static::assertArrayHasKey('wp', $result);
        static::assertArrayHasKey('ws', $result);
        static::assertArrayHasKey('wo', $result);
    }

    public function testToArrayWithoutWatermarkExcludesWatermarkKeys(): void
    {
        $result = (new Options(200))->toArray();
        static::assertArrayNotHasKey('wu', $result);
        static::assertArrayNotHasKey('wp', $result);
        static::assertArrayNotHasKey('ws', $result);
        static::assertArrayNotHasKey('wo', $result);
    }

    public function testToArrayIncludesSignatureWhenRequested(): void
    {
        $result = (new Options(signature: 'abc123'))->toArray(true);
        static::assertArrayHasKey(Options::SIGNATURE_KEY, $result);
        static::assertSame('abc123', $result[Options::SIGNATURE_KEY]);
    }

    public function testToArrayExcludesSignatureWhenFalse(): void
    {
        $result = (new Options(signature: 'abc123'))->toArray(false);
        static::assertArrayNotHasKey(Options::SIGNATURE_KEY, $result);
    }

    public function testBuildQueryEmpty(): void
    {
        static::assertSame('', (new Options())->buildQuery());
    }

    public function testBuildQueryWithDimensions(): void
    {
        static::assertSame('w=200&h=100', (new Options(200, 100))->buildQuery());
    }

    public function testBuildQueryExcludesSignatureWhenFalse(): void
    {
        $query = (new Options(200, signature: 'sig'))->buildQuery(false);
        static::assertStringNotContainsString('signature', $query);
    }

    public function testHasSignatureReturnsFalseByDefault(): void
    {
        static::assertFalse((new Options())->hasSignature());
    }

    public function testHasSignatureReturnsTrueWhenSet(): void
    {
        static::assertTrue((new Options(signature: 'abc'))->hasSignature());
    }

    public function testSetSignatureReturnsNewImmutableInstance(): void
    {
        $original = new Options(200);
        $new = $original->setSignature('xyz');

        static::assertNotSame($original, $new);
        static::assertSame('xyz', $new->signature);
        static::assertNull($original->signature);
    }

    public function testSetSignaturePreservesOtherValues(): void
    {
        $original = new Options(200, 100, watermarkUrl: 'http://example.com/wm.png');
        $new = $original->setSignature('xyz');

        static::assertSame(200, $new->width);
        static::assertSame(100, $new->height);
        static::assertSame('http://example.com/wm.png', $new->watermarkUrl);
    }

    public function testFromArrayWithShortAliases(): void
    {
        $options = Options::fromArray(['w' => 200, 'h' => 100]);
        static::assertSame(200, $options->width);
        static::assertSame(100, $options->height);
    }

    public function testFromArrayWithLongAliases(): void
    {
        $options = Options::fromArray(['width' => 300, 'height' => 150]);
        static::assertSame(300, $options->width);
        static::assertSame(150, $options->height);
    }

    public function testFromArrayWithWatLegacyAliases(): void
    {
        $options = Options::fromArray(
            [
                'wat_url' => 'http://example.com/wm.png',
                'wat_position' => 'top',
                'wat_scale' => 80,
                'wat_opacity' => 40,
            ]
        );

        static::assertSame('http://example.com/wm.png', $options->watermarkUrl);
        static::assertSame('top', $options->watermarkGravity);
        static::assertSame(80, $options->watermarkScale);
        static::assertSame(40, $options->watermarkOpacity);
    }

    public function testFromArrayWithEmptyArrayUsesDefaults(): void
    {
        $options = Options::fromArray([]);
        static::assertNull($options->width);
        static::assertNull($options->height);
        static::assertNull($options->watermarkUrl);
        static::assertSame('center', $options->watermarkGravity);
        static::assertSame(75, $options->watermarkScale);
        static::assertSame(50, $options->watermarkOpacity);
    }

    public function testFromArrayNormalizesStringDimensionsToInt(): void
    {
        $options = Options::fromArray(['w' => '200', 'h' => '100']);
        static::assertSame(200, $options->width);
        static::assertSame(100, $options->height);
    }

    public function testToArrayIncludesVersionWhenSet(): void
    {
        $result = (new Options(version: '2'))->toArray();
        static::assertArrayHasKey('v', $result);
        static::assertSame('2', $result['v']);
    }

    public function testToArrayExcludesVersionWhenNull(): void
    {
        $result = (new Options())->toArray();
        static::assertArrayNotHasKey('v', $result);
    }

    public function testBuildQueryWithVersion(): void
    {
        static::assertSame('w=200&v=2', (new Options(200, version: '2'))->buildQuery(false));
    }

    public function testFromArrayWithVersionShortAlias(): void
    {
        $options = Options::fromArray(['v' => '2']);
        static::assertSame('2', $options->version);
    }

    public function testFromArrayWithVersionLongAlias(): void
    {
        $options = Options::fromArray(['version' => '2']);
        static::assertSame('2', $options->version);
    }

    public function testSetSignaturePreservesVersion(): void
    {
        $original = new Options(200, version: 'abc');
        $new = $original->setSignature('xyz');

        static::assertSame('abc', $new->version);
        static::assertSame(200, $new->width);
    }

    public function testFormatIsReadFromFmOrFormatAndNormalized(): void
    {
        static::assertSame('webp', Options::fromArray(['fm' => 'WEBP'])->format);
        static::assertSame('avif', Options::fromArray(['format' => 'avif'])->format);
        static::assertNull(Options::fromArray(['fm' => 'bmp'])->format);
        static::assertNull(Options::fromArray([])->format);
    }

    public function testFormatIsPartOfTheQuery(): void
    {
        static::assertSame('w=100&fm=avif', (new Options(100, format: 'avif'))->buildQuery());
    }

    public function testWithFormatKeepsTheOtherOptions(): void
    {
        $options = (new Options(100, 50, version: '2'))->withFormat('webp');

        static::assertSame(['w' => 100, 'h' => 50, 'v' => '2', 'fm' => 'webp'], $options->toArray());
    }

    public function testDimensionsAreCappedLikeTheCdn(): void
    {
        $options = Options::fromArray(['w' => '50000', 'h' => '99999']);

        static::assertSame(Options::MAX_DIMENSION, $options->width);
        static::assertSame(Options::MAX_DIMENSION, $options->height);
    }

    public function testZeroOrNegativeDimensionsAreIgnored(): void
    {
        $options = Options::fromArray(['w' => '-5', 'h' => '0']);

        static::assertNull($options->width);
        static::assertNull($options->height);
        static::assertSame([], $options->toArray());
    }

    public function testWatermarkScaleAndOpacityAreKeptWithinPercentages(): void
    {
        $options = new Options(watermarkUrl: 'example.com/wm.png', watermarkScale: 500, watermarkOpacity: -20);

        static::assertSame(100, $options->watermarkScale);
        static::assertSame(0, $options->watermarkOpacity);
    }
}
