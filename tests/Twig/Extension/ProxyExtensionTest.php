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

namespace BaBeuloula\CdnPhpBundle\Tests\Twig\Extension;

use BaBeuloula\CdnPhpBundle\Options;
use BaBeuloula\CdnPhpBundle\Signer;
use BaBeuloula\CdnPhpBundle\Twig\Extension\ProxyExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\TwigFunction;

final class ProxyExtensionTest extends TestCase
{
    private const ROUTE_NAME = 'app_cdn';
    private const ROUTE_PARAMETER = 'path';
    private const GENERATED_URL = 'http://example.com/cdn/image.jpg';

    /** @var RouterInterface&MockObject */
    private RouterInterface $router;

    protected function setUp(): void
    {
        $this->router = $this->createMock(RouterInterface::class);
        $this->router->method('generate')->willReturn(self::GENERATED_URL);
    }

    public function testGetFunctionsReturnsTwoFunctions(): void
    {
        $functions = $this->makeExtension()->getFunctions();

        static::assertCount(2, $functions);
        static::assertContainsOnlyInstancesOf(TwigFunction::class, $functions);

        $names = array_map(static fn (TwigFunction $f) => $f->getName(), $functions);
        static::assertContains('cdn_php', $names);
        static::assertContains('cdn', $names);
    }

    public function testCdnPhpWithNoOptionsAndEncryptionDisabledReturnsUrl(): void
    {
        $url = $this->makeExtension()->cdnPhp('image.jpg');

        static::assertSame(self::GENERATED_URL, $url);
    }

    public function testCdnPhpWithOptionsAppendsQueryString(): void
    {
        $url = $this->makeExtension()->cdnPhp('image.jpg', ['w' => 200]);

        static::assertStringContainsString('?', $url);
        static::assertStringContainsString('w=200', $url);
    }

    public function testCdnPhpWithEmptyQueryNoTrailingQuestionMark(): void
    {
        $url = $this->makeExtension()->cdnPhp('image.jpg', []);

        static::assertStringEndsNotWith('?', $url);
    }

    public function testCdnPhpStripsLeadingSlashFromFile(): void
    {
        $this->router->expects(static::once())
            ->method('generate')
            ->with(
                self::ROUTE_NAME,
                [self::ROUTE_PARAMETER => 'image.jpg'],
                UrlGeneratorInterface::ABSOLUTE_URL,
            )
            ->willReturn(self::GENERATED_URL);

        $this->makeExtension()->cdnPhp('/image.jpg');
    }

    public function testCdnPhpCallsRouterWithAbsoluteUrl(): void
    {
        $this->router->expects(static::once())
            ->method('generate')
            ->with(
                static::anything(),
                static::anything(),
                UrlGeneratorInterface::ABSOLUTE_URL,
            )
            ->willReturn(self::GENERATED_URL);

        $this->makeExtension()->cdnPhp('image.jpg');
    }

    public function testCdnPhpWithEncryptionEnabledAddsSignature(): void
    {
        $url = $this->makeExtension(
            encryptedParameters: true,
            signer: new Signer('test-secret'),
        )->cdnPhp('image.jpg', ['w' => 200]);

        static::assertStringContainsString('signature=', $url);
    }

    public function testSignatureOfTheGeneratedUrlIsValidForItsFileOnly(): void
    {
        $signer = new Signer('test-secret');
        $url = $this->makeExtension(encryptedParameters: true, signer: $signer)->cdnPhp('/images/a.jpg', ['w' => 200]);

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $options = Options::fromArray($query);

        static::assertTrue($signer->isValid($options, 'images/a.jpg'));
        static::assertFalse($signer->isValid($options, 'images/b.jpg'));
    }

    public function testCdnPhpWithEncryptionDisabledNoSignature(): void
    {
        $url = $this->makeExtension(
            encryptedParameters: false,
            signer: new Signer('test-secret'),
        )->cdnPhp('image.jpg', ['w' => 200]);

        static::assertStringNotContainsString('signature=', $url);
    }

    public function testExplicitEnableEncrypterTrueOverridesDefaultFalse(): void
    {
        $url = $this->makeExtension(
            encryptedParameters: false,
            signer: new Signer('test-secret'),
        )->cdnPhp('image.jpg', ['w' => 200], true);

        static::assertStringContainsString('signature=', $url);
    }

    public function testExplicitEnableEncrypterFalseOverridesDefaultTrue(): void
    {
        $url = $this->makeExtension(
            encryptedParameters: true,
            signer: new Signer('test-secret'),
        )->cdnPhp('image.jpg', ['w' => 200], false);

        static::assertStringNotContainsString('signature=', $url);
    }

    public function testCdnPhpWithEncryptionAndEmptyQueryAppendsNothing(): void
    {
        // Disabled signer (null key) returns empty query for options with no values
        $url = $this->makeExtension(encryptedParameters: true)->cdnPhp('image.jpg');

        static::assertStringEndsNotWith('?', $url);
    }

    private function makeExtension(bool $encryptedParameters = false, ?Signer $signer = null): ProxyExtension
    {
        return new ProxyExtension(
            $this->router,
            self::ROUTE_NAME,
            self::ROUTE_PARAMETER,
            $signer ?? new Signer(),
            $encryptedParameters,
        );
    }
}
