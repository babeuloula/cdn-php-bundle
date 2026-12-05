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
use BaBeuloula\CdnPhpBundle\Signer;
use PHPUnit\Framework\TestCase;

final class SignerTest extends TestCase
{
    public function testIsEnabledWithNull(): void
    {
        static::assertFalse((new Signer(null))->isEnabled());
    }

    public function testIsEnabledWithEmptyString(): void
    {
        static::assertFalse((new Signer(''))->isEnabled());
    }

    public function testIsEnabledWithKey(): void
    {
        static::assertTrue((new Signer('secret'))->isEnabled());
    }

    public function testCalcSignatureIsDeterministic(): void
    {
        $signer = new Signer('my-secret');
        $options = new Options(200, 100);

        static::assertSame($signer->calcSignature($options, 'a.jpg'), $signer->calcSignature($options, '/a.jpg'));
    }

    public function testCalcSignatureMatchesExpectedHmac(): void
    {
        $signer = new Signer('my-secret');
        $options = new Options(200, 100);
        $expected = hash_hmac('sha256', 'images/a.jpg?' . $options->buildQuery(false), 'my-secret');

        static::assertSame($expected, $signer->calcSignature($options, 'images/a.jpg'));
    }

    public function testSignWithDisabledSignerReturnsRawQuery(): void
    {
        $query = (new Signer(null))->sign(new Options(200), 'a.jpg');
        static::assertStringNotContainsString('signature=', $query);
        static::assertSame('w=200', $query);
    }

    public function testSignWithEnabledSignerAddsSignature(): void
    {
        $query = (new Signer('key'))->sign(new Options(200), 'a.jpg');
        static::assertStringContainsString('signature=', $query);
    }

    public function testIsValidReturnsTrueForCorrectSignature(): void
    {
        $signer = new Signer('key');
        $options = new Options(200, 100);
        $signature = $signer->calcSignature($options, 'a.jpg');
        $signed = new Options(200, 100, signature: $signature);

        static::assertTrue($signer->isValid($signed, 'a.jpg'));
        // The same signature is not valid for another file
        static::assertFalse($signer->isValid($signed, 'b.jpg'));
    }

    public function testIsValidReturnsFalseForWrongSignature(): void
    {
        $signer = new Signer('key');
        $options = new Options(200, 100, signature: 'wrong-signature');

        static::assertFalse($signer->isValid($options, 'a.jpg'));
    }

    public function testIsCdnSigningEnabledWithNull(): void
    {
        static::assertFalse((new Signer(null, null))->isCdnSigningEnabled());
    }

    public function testIsCdnSigningEnabledWithKey(): void
    {
        static::assertTrue((new Signer(null, 'cdn-key'))->isCdnSigningEnabled());
    }

    public function testSignCdnRequestReturnsExpiresAndSig(): void
    {
        $result = (new Signer(null, 'cdn-key'))->signCdnRequest('images/foo.jpg');

        static::assertGreaterThan(time(), $result['expires']);
        static::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['sig']);
    }

    public function testSignCdnRequestExpiresIsStableWithinAWindow(): void
    {
        $ttl = 3600;
        $signer = new Signer(null, 'cdn-key', $ttl);
        $result = $signer->signCdnRequest('img.jpg');

        static::assertSame(0, $result['expires'] % $ttl);
        static::assertGreaterThanOrEqual(time() + $ttl, $result['expires']);
        static::assertLessThanOrEqual(time() + 2 * $ttl, $result['expires']);
        static::assertSame($result, $signer->signCdnRequest('img.jpg'));
    }

    public function testSignCdnRequestSignsTheParametersSortedAndEncoded(): void
    {
        $signer = new Signer(null, 'cdn-key', 3600, 'https://cdn.example.com/example.com/');
        $result = $signer->signCdnRequest('img.jpg', ['w' => 300, 'fm' => 'webp', 'wu' => 'example.com/a b.png', 'sig' => 'ignored']);

        // Same computation as cdn-php UrlSigner::payload()
        static::assertSame(
            hash_hmac('sha256', 'https://example.com/img.jpg?fm=webp&w=300&wu=example.com%2Fa%20b.png:' . $result['expires'], 'cdn-key'),
            $result['sig'],
        );
    }

    public function testSignCdnRequestSignsTheSourceUrlResolvedFromTheProxyUrl(): void
    {
        $signer = new Signer(null, 'cdn-key', 3600, 'https://cdn.example.com/www.example.com/');
        $result = $signer->signCdnRequest('images/www.logo.png');

        // Same computation as cdn-php UrlSigner::verify()
        static::assertSame(
            hash_hmac('sha256', 'https://example.com/images/www.logo.png:' . $result['expires'], 'cdn-key'),
            $result['sig'],
        );
    }

    public function testSignCdnRequestResolvesTheCdnAlias(): void
    {
        $signer = new Signer(null, 'cdn-key', 3600, 'https://cdn.example.com/_ex_/', ['ex' => 'example.com/secret']);

        static::assertSame('https://example.com/secret/images/foo.jpg', $signer->resolveSourceUrl('/images/foo.jpg'));
    }

    public function testSignCdnRequestWithAnUnknownAliasThrows(): void
    {
        $signer = new Signer(null, 'cdn-key', 3600, 'https://cdn.example.com/_ex_/');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The CDN alias "ex"');

        $signer->signCdnRequest('images/foo.jpg');
    }

    public function testSourceUrlWithoutProxyPathUsesTheFile(): void
    {
        $signer = new Signer(null, 'cdn-key', 3600, 'https://cdn.example.com');

        static::assertSame('https://example.com/a.jpg', $signer->resolveSourceUrl('https://www.example.com/a.jpg'));
    }

    public function testSignCdnRequestNormalizesLeadingSlash(): void
    {
        $signer = new Signer(null, 'cdn-key', 3600);
        $withSlash = $signer->signCdnRequest('/images/foo.jpg');
        $withoutSlash = $signer->signCdnRequest('images/foo.jpg');

        static::assertSame($withSlash['sig'], $withoutSlash['sig']);
    }

    public function testIsValidIsAlwaysFalseWithoutSecretKey(): void
    {
        $options = new Options(200);
        // HMAC with an empty key: anyone could compute it
        $signed = new Options(200, signature: hash_hmac('sha256', 'a.jpg?' . $options->buildQuery(false), ''));

        static::assertFalse((new Signer(null))->isValid($signed, 'a.jpg'));
        static::assertFalse((new Signer(''))->isValid($signed, 'a.jpg'));
    }

    public function testIsValidIsFalseWithoutSignature(): void
    {
        static::assertFalse((new Signer('key'))->isValid(new Options(200), 'a.jpg'));
    }
}
