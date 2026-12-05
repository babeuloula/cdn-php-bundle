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

use BaBeuloula\CdnPhpBundle\AbstractHandler;
use BaBeuloula\CdnPhpBundle\Exception\FileNotFoundException;
use BaBeuloula\CdnPhpBundle\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AbstractHandlerTest extends TestCase
{
    /** @return \Generator<string, array{string}> */
    public static function traversalProvider(): \Generator
    {
        yield 'parent segment' => ['../config/secrets.jpg'];
        yield 'nested parent segment' => ['images/../../etc/passwd'];
        yield 'backslash' => ['images\\..\\..\\secret.jpg'];
        yield 'null byte' => ["images/foo.jpg\0.png"];
    }

    public function testAssetsPathAddsTrailingSlash(): void
    {
        static::assertSame('/assets/', $this->getAssetsPath($this->makeHandler('/assets')));
    }

    public function testAssetsPathStripsExtraTrailingSlashes(): void
    {
        static::assertSame('/assets/', $this->getAssetsPath($this->makeHandler('/assets///')));
    }

    public function testAssetsPathAlreadyWithTrailingSlash(): void
    {
        static::assertSame('/assets/', $this->getAssetsPath($this->makeHandler('/assets/')));
    }

    public function testNormalizeFileStripsLeadingSlash(): void
    {
        static::assertSame('images/foo.jpg', $this->normalizeFile($this->makeHandler('/assets/'), '/images/foo.jpg'));
    }

    public function testNormalizeFileWithNoLeadingSlash(): void
    {
        static::assertSame('images/foo.jpg', $this->normalizeFile($this->makeHandler('/assets/'), 'images/foo.jpg'));
    }

    #[DataProvider('traversalProvider')]
    public function testNormalizeFileRejectsPathTraversal(string $file): void
    {
        $this->expectException(FileNotFoundException::class);

        $this->normalizeFile($this->makeHandler('/assets/'), $file);
    }

    public function testNormalizeFileAcceptsDotsInNames(): void
    {
        static::assertSame('images/my..file.v2.jpg', $this->normalizeFile($this->makeHandler('/assets/'), 'images/my..file.v2.jpg'));
    }

    public function testParseHeadersExtractsKnownHeaders(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [],
            [],
            [],
            [
                'HTTP_ACCEPT' => 'image/webp,image/*',
                'HTTP_USER_AGENT' => 'Mozilla/5.0',
                'HTTP_ACCEPT_LANGUAGE' => 'fr-FR',
            ]
        );

        $headers = $this->makeHandler('/assets/')->parseHeaders($request);

        static::assertArrayHasKey('accept', $headers);
        static::assertArrayHasKey('user-agent', $headers);
        static::assertArrayHasKey('accept-language', $headers);
        static::assertSame('image/webp,image/*', $headers['accept']);
        static::assertSame('Mozilla/5.0', $headers['user-agent']);
        static::assertSame('fr-FR', $headers['accept-language']);
    }

    public function testParseHeadersForwardsConditionalHeaders(): void
    {
        $request = new Request([], [], [], [], [], [
            'HTTP_IF_NONE_MATCH' => '"abc"',
            'HTTP_IF_MODIFIED_SINCE' => 'Wed, 21 Oct 2026 07:28:00 GMT',
        ]);

        $headers = $this->makeHandler('/assets/')->parseHeaders($request);

        static::assertSame('"abc"', $headers['if-none-match'] ?? null);
        static::assertSame('Wed, 21 Oct 2026 07:28:00 GMT', $headers['if-modified-since'] ?? null);
    }

    public function testParseHeadersIgnoresUnknownHeaders(): void
    {
        $request = Request::create(
            '/',
            'GET',
            [],
            [],
            [],
            [
                'HTTP_X_CUSTOM' => 'value',
                'HTTP_AUTHORIZATION' => 'Bearer token',
            ]
        );

        $headers = $this->makeHandler('/assets/')->parseHeaders($request);

        static::assertArrayNotHasKey('x-custom', $headers);
        static::assertArrayNotHasKey('authorization', $headers);
    }

    public function testParseHeadersOmitsAbsentHeaders(): void
    {
        // Use new Request() directly to avoid Request::create() defaults (HTTP_ACCEPT, HTTP_ACCEPT_LANGUAGE)
        $request = new Request([], [], [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0']);

        $headers = $this->makeHandler('/assets/')->parseHeaders($request);

        static::assertArrayHasKey('user-agent', $headers);
        static::assertArrayNotHasKey('accept', $headers);
        static::assertArrayNotHasKey('accept-language', $headers);
    }

    private function makeHandler(string $assetsPath): AbstractHandler
    {
        // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
        return new class($assetsPath) extends AbstractHandler {
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
            public function response(string $file, ?Options $options = null, array $headers = []): Response
            {
                return new Response();
            }
        };
    }

    private function getAssetsPath(AbstractHandler $handler): string
    {
        /** @var string $value */
        $value = (new \ReflectionProperty(AbstractHandler::class, 'assetsPath'))->getValue($handler);

        return $value;
    }

    private function normalizeFile(AbstractHandler $handler, string $file): string
    {
        /** @var string $value */
        $value = (new \ReflectionMethod(AbstractHandler::class, 'normalizeFile'))->invoke($handler, $file);

        return $value;
    }
}
