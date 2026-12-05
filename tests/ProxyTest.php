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

use BaBeuloula\CdnPhpBundle\Exception\FetchAssetException;
use BaBeuloula\CdnPhpBundle\Exception\FileNotFoundException;
use BaBeuloula\CdnPhpBundle\FallbackHandler\FallbackHandlerInterface;
use BaBeuloula\CdnPhpBundle\Options;
use BaBeuloula\CdnPhpBundle\Proxy;
use BaBeuloula\CdnPhpBundle\Signer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ProxyTest extends TestCase
{
    private const CDN_URL = 'http://cdn.example.com/';
    private const ASSETS_PATH = '/var/www/assets/';

    /** @var Filesystem&MockObject */
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = $this->createMock(Filesystem::class);
    }

    /** @return \Generator<string, array{MockResponse}> */
    public static function cdnUnavailableProvider(): \Generator
    {
        yield 'network error' => [new MockResponse('', ['error' => 'Connection refused'])];
        yield '500' => [new MockResponse('', ['http_code' => 500])];
        yield '503' => [new MockResponse('', ['http_code' => 503])];
    }

    /** @return \Generator<string, array{int}> */
    public static function cdnRefusalProvider(): \Generator
    {
        yield 'bad request' => [400];
        yield 'forbidden' => [403];
        yield 'gone' => [410];
        yield 'unsupported media type' => [415];
    }

    private static function content(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    public function testResponseFetchesCdnAndCopiesWhitelistedHeaders(): void
    {
        $client = new MockHttpClient(
            new MockResponse(
                'img-content',
                [
                    'response_headers' => [
                        'content-type' => ['image/jpeg'],
                        'cache-control' => ['max-age=3600'],
                        'etag' => ['"abc123"'],
                        'last-modified' => ['Mon, 01 Jan 2024 00:00:00 GMT'],
                        'expires' => ['Mon, 01 Jan 2025 00:00:00 GMT'],
                        'content-encoding' => ['identity'],
                        'content-length' => ['11'],
                        'vary' => ['Accept'],
                        'x-content-type-options' => ['nosniff'],
                        'x-dominant-color' => ['#ff0000'],
                        'x-custom-header' => ['custom-value'],
                        'cf-cache-status' => ['HIT'],
                        'cf-ray' => ['abc123-CDG'],
                    ],
                ]
            )
        );

        $response = $this->makeProxy($client)->response('image.jpg');

        static::assertSame(200, $response->getStatusCode());
        static::assertInstanceOf(StreamedResponse::class, $response);
        static::assertSame('img-content', self::content($response));
        static::assertSame('image/jpeg', $response->headers->get('content-type'));
        static::assertStringContainsString('max-age=3600', (string) $response->headers->get('cache-control'));
        static::assertSame('"abc123"', $response->headers->get('etag'));
        static::assertSame('nosniff', $response->headers->get('x-content-type-options'));
        static::assertSame('#ff0000', $response->headers->get('x-dominant-color'));
        // Any other header of the CDN is dropped
        static::assertFalse($response->headers->has('x-custom-header'));
        static::assertFalse($response->headers->has('cf-cache-status'));
        static::assertFalse($response->headers->has('cf-ray'));
        static::assertFalse($response->headers->has('content-length'));
    }

    public function testResponseSetsNoCacheControlHeader(): void
    {
        $client = new MockHttpClient(new MockResponse('content'));
        $response = $this->makeProxy($client)->response('image.jpg');

        static::assertSame('true', $response->headers->get(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
    }

    public function testResponseIgnoresNonXNonWhitelistedHeaders(): void
    {
        $client = new MockHttpClient(
            new MockResponse(
                'content',
                [
                    'response_headers' => ['server' => ['Apache']],
                ]
            )
        );

        $response = $this->makeProxy($client)->response('image.jpg');

        static::assertFalse($response->headers->has('server'));
    }

    public function testResponseDropsUnknownXPrefixedHeaders(): void
    {
        $client = new MockHttpClient(
            new MockResponse(
                'content',
                [
                    'response_headers' => ['x-my-custom' => ['my-value']],
                ]
            )
        );

        $response = $this->makeProxy($client)->response('image.jpg');

        static::assertFalse($response->headers->has('x-my-custom'));
    }

    public function testResponseNeverForwardsAccessControlHeadersFromCdn(): void
    {
        $client = new MockHttpClient(
            new MockResponse(
                'font-content',
                [
                    'response_headers' => [
                        'access-control-allow-origin' => ['https://example.com'],
                        'access-control-expose-headers' => ['Content-Length'],
                    ],
                ]
            )
        );

        $response = $this->makeProxy($client, corsAllowOrigin: null)->response('font.woff2');

        static::assertFalse($response->headers->has('access-control-allow-origin'));
        static::assertFalse($response->headers->has('access-control-expose-headers'));
    }

    public function testResponseSetsCorsAllowOriginWhenConfigured(): void
    {
        $client = new MockHttpClient(new MockResponse('font-content'));

        $response = $this->makeProxy($client, corsAllowOrigin: '*')->response('font.woff2');

        static::assertSame('*', $response->headers->get('access-control-allow-origin'));
        static::assertSame('X-Dominant-Color', $response->headers->get('access-control-expose-headers'));
    }

    public function testResponseDoesNotSetCorsHeaderWhenCorsAllowOriginIsNull(): void
    {
        $client = new MockHttpClient(new MockResponse('font-content'));

        $response = $this->makeProxy($client, corsAllowOrigin: null)->response('font.woff2');

        static::assertFalse($response->headers->has('access-control-allow-origin'));
    }

    public function testConfiguredCorsOriginOverridesCdnCorsHeader(): void
    {
        $client = new MockHttpClient(
            new MockResponse(
                'font-content',
                ['response_headers' => ['access-control-allow-origin' => ['https://cdn.example.com']]]
            )
        );

        $response = $this->makeProxy($client, corsAllowOrigin: '*')->response('font.woff2');

        static::assertSame('*', $response->headers->get('access-control-allow-origin'));
    }

    public function testResponseDropsCfPrefixedHeaders(): void
    {
        $client = new MockHttpClient(
            new MockResponse(
                'content',
                [
                    'response_headers' => [
                        'cf-cache-status' => ['MISS'],
                        'cf-ray' => ['xyz789-LHR'],
                    ],
                ]
            )
        );

        $response = $this->makeProxy($client)->response('image.jpg');

        static::assertFalse($response->headers->has('cf-cache-status'));
        static::assertFalse($response->headers->has('cf-ray'));
    }

    public function testResponseNormalizesFileStrippingLeadingSlash(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $this->makeProxy($client)->response('/image.jpg');

        static::assertStringContainsString(self::CDN_URL . 'image.jpg', $requestedUrl);
        static::assertStringNotContainsString('//image.jpg', $requestedUrl);
    }

    public function testCheckAssetsEnabledFileExists(): void
    {
        $this->filesystem->expects(static::once())
            ->method('exists')
            ->willReturn(true);

        $client = new MockHttpClient(new MockResponse('content'));
        $this->makeProxy($client, checkAssets: true)->response('image.jpg');
    }

    public function testCheckAssetsEnabledFileMissingThrowsFileNotFoundException(): void
    {
        $this->filesystem->expects(static::once())
            ->method('exists')
            ->willReturn(false);

        $client = new MockHttpClient(new MockResponse('content'));

        $this->expectException(FileNotFoundException::class);
        $this->makeProxy($client, checkAssets: true)->response('image.jpg');
    }

    public function testCheckAssetsDisabledNeverCallsFilesystem(): void
    {
        $this->filesystem->expects(static::never())->method('exists');

        $client = new MockHttpClient(new MockResponse('content'));
        $this->makeProxy($client, checkAssets: false)->response('image.jpg');
    }

    public function testCdnUrlEncodesThePathAndHasNoEmptyQuery(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $this->makeProxy($client)->response('images/my photo#1.jpg');

        static::assertSame(self::CDN_URL . 'images/my%20photo%231.jpg?fm=jpg', $requestedUrl);
    }

    public function testCdnSignatureCoversTheEncodedPath(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $signer = new Signer(null, 'test-cdn-secret', 3600, 'http://cdn.example.com/example.com/');
        $proxy = new Proxy(self::ASSETS_PATH, false, $this->filesystem, $client, 'http://cdn.example.com/example.com/', $signer);
        $proxy->response('my photo.jpg');

        parse_str((string) parse_url($requestedUrl, \PHP_URL_QUERY), $query);
        $expires = $query['expires'] ?? '';
        static::assertIsString($expires);
        static::assertSame(
            // Same payload as cdn-php UrlSigner::payload(): the parameters sent to the CDN are signed too
            hash_hmac('sha256', 'https://example.com/my%20photo.jpg?fm=jpg:' . $expires, 'test-cdn-secret'),
            $query['sig'] ?? null,
        );
    }

    public function testNotModifiedResponseFromTheCdnIsForwarded(): void
    {
        $sentHeaders = [];
        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$sentHeaders): MockResponse {
                $sentHeaders = $options['headers'] ?? [];

                return new MockResponse('', ['http_code' => 304, 'response_headers' => ['etag' => ['"abc"'], 'cache-control' => ['public, max-age=60']]]);
            }
        );

        $response = $this->makeProxy($client)->response('image.jpg', null, ['if-none-match' => '"abc"']);

        static::assertSame(304, $response->getStatusCode());
        static::assertSame('', (string) $response->getContent());
        static::assertSame('"abc"', $response->headers->get('etag'));
        static::assertContains('if-none-match: "abc"', $sentHeaders);
    }

    public function testFormatIsNegotiatedFromTheAcceptHeader(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content', ['response_headers' => ['content-type' => ['image/avif']]]);
            }
        );

        $response = $this->makeProxy($client)->response('image.jpg', new Options(200), ['accept' => 'image/avif,image/webp,*/*']);

        static::assertSame(self::CDN_URL . 'image.jpg?w=200&fm=avif', $requestedUrl);
        static::assertSame('Accept', $response->headers->get('Vary'));
    }

    public function testExplicitFormatIsSentAsIs(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $response = $this->makeProxy($client)->response('image.jpg', new Options(format: 'webp'), ['accept' => 'image/avif']);

        static::assertSame(self::CDN_URL . 'image.jpg?fm=webp', $requestedUrl);
        static::assertNull($response->headers->get('Vary'));
    }

    public function testFormatIsNotNegotiatedForStaticAssets(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('body{}');
            }
        );

        $response = $this->makeProxy($client)->response('css/app.css', null, ['accept' => 'text/css,*/*']);

        static::assertSame(self::CDN_URL . 'css/app.css', $requestedUrl);
        static::assertNull($response->headers->get('Vary'));
    }

    public function testResponseWithOptionsBuildsQueryString(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $this->makeProxy($client)->response('image.jpg', new Options(200, 100));

        static::assertStringContainsString('w=200&h=100', $requestedUrl);
    }

    public function testResponseWithCdnSigningAppendsExpiresAndSig(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $signer = new Signer(null, 'test-cdn-secret');
        $this->makeProxy($client, signer: $signer)->response('image.jpg');

        static::assertStringContainsString('expires=', $requestedUrl);
        static::assertStringContainsString('sig=', $requestedUrl);
    }

    public function testResponseWithCdnSigningAndOptionsAppendsToExistingQuery(): void
    {
        $requestedUrl = '';
        $client = new MockHttpClient(
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
            static function (string $method, string $url) use (&$requestedUrl): MockResponse {
                $requestedUrl = $url;

                return new MockResponse('content');
            }
        );

        $signer = new Signer(null, 'test-cdn-secret');
        $this->makeProxy($client, signer: $signer)->response('image.jpg', new Options(200));

        static::assertStringContainsString('w=200', $requestedUrl);
        static::assertStringContainsString('expires=', $requestedUrl);
        static::assertStringContainsString('sig=', $requestedUrl);
    }

    public function testHttpTimeoutIsConfigurable(): void
    {
        $capturedOptions = [];
        $client = new MockHttpClient(
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
            static function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
                $capturedOptions = $options;

                return new MockResponse('content');
            }
        );

        $this->makeProxy($client)->response('image.jpg');
        static::assertSame(10.0, $capturedOptions['timeout']);

        $this->makeProxy($client, timeout: 3)->response('image.jpg');
        static::assertSame(3.0, $capturedOptions['timeout']);
    }

    #[DataProvider('cdnUnavailableProvider')]
    public function testFallbackTakesOverWhenTheCdnIsUnavailable(MockResponse $cdnResponse): void
    {
        $fallbackResponse = new Response('fallback-content', 200, ['content-type' => 'image/jpeg']);
        $fallback = $this->createMock(FallbackHandlerInterface::class);
        $fallback->expects(static::once())
            ->method('response')
            ->willReturn($fallbackResponse);

        $response = $this->makeProxy(new MockHttpClient($cdnResponse), fallback: $fallback)->response('image.jpg');

        static::assertSame('fallback-content', $response->getContent());
    }

    #[DataProvider('cdnUnavailableProvider')]
    public function testUnavailableCdnWithoutFallbackThrowsFetchAssetException(MockResponse $cdnResponse): void
    {
        $this->expectException(FetchAssetException::class);
        $this->makeProxy(new MockHttpClient($cdnResponse))->response('image.jpg');
    }

    public function testCdnNotFoundThrowsNotFoundHttpExceptionWithoutFallback(): void
    {
        $fallback = $this->createMock(FallbackHandlerInterface::class);
        $fallback->expects(static::never())->method('response');

        $this->expectException(NotFoundHttpException::class);
        $this->makeProxy(new MockHttpClient(new MockResponse('', ['http_code' => 404])), fallback: $fallback)->response('image.jpg');
    }

    #[DataProvider('cdnRefusalProvider')]
    public function testCdnRefusalIsNotProcessedByTheFallback(int $status): void
    {
        $fallback = $this->createMock(FallbackHandlerInterface::class);
        $fallback->expects(static::never())->method('response');

        $this->expectException(FetchAssetException::class);
        $this->makeProxy(new MockHttpClient(new MockResponse('', ['http_code' => $status])), fallback: $fallback)->response('image.jpg');
    }

    public function testUnexpectedErrorThrowsFetchAssetException(): void
    {
        $client = new MockHttpClient(
            static function (): never {
                throw new \LogicException('Unexpected');
            }
        );

        $this->expectException(FetchAssetException::class);
        $this->makeProxy($client)->response('image.jpg');
    }

    public function testHandleRequestForwardsTheQueryOptionsAndHeaders(): void
    {
        $requestedUrl = '';
        $sentHeaders = [];
        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$requestedUrl, &$sentHeaders): MockResponse {
                $requestedUrl = $url;
                $sentHeaders = $options['headers'] ?? [];

                return new MockResponse('content');
            }
        );

        $request = Request::create('/cdn/image.jpg?w=300', server: ['HTTP_ACCEPT' => 'image/webp']);
        $response = $this->makeProxy($client)->handleRequest($request, 'image.jpg');

        static::assertSame(200, $response->getStatusCode());
        static::assertStringContainsString('w=300', $requestedUrl);
        static::assertStringContainsString('fm=webp', $requestedUrl);
        static::assertContains('accept: image/webp', $sentHeaders);
    }

    public function testHandleRequestChecksTheSignatureWhenParametersAreEncrypted(): void
    {
        $client = new MockHttpClient(new MockResponse('content'));
        $signer = new Signer('app-secret');
        $proxy = $this->makeProxy($client, signer: $signer, encryptedParameters: true);

        $query = $signer->sign(new Options(300), 'image.jpg');
        static::assertSame(200, $proxy->handleRequest(Request::create('/cdn/image.jpg?' . $query), 'image.jpg')->getStatusCode());

        $this->expectException(AccessDeniedHttpException::class);
        $proxy->handleRequest(Request::create('/cdn/image.jpg?' . str_replace('w=300', 'w=5000', $query)), 'image.jpg');
    }

    public function testHandleRequestRefusesAMissingSignatureWhenParametersAreEncrypted(): void
    {
        $proxy = $this->makeProxy(new MockHttpClient(new MockResponse('content')), signer: new Signer('app-secret'), encryptedParameters: true);

        $this->expectException(AccessDeniedHttpException::class);
        $proxy->handleRequest(Request::create('/cdn/image.jpg?w=300'), 'image.jpg');
    }

    private function makeProxy(
        MockHttpClient $client,
        bool $checkAssets = false,
        ?FallbackHandlerInterface $fallback = null,
        ?Signer $signer = null,
        ?string $corsAllowOrigin = '*',
        bool $encryptedParameters = false,
        int $timeout = 10,
    ): Proxy {
        return new Proxy(
            self::ASSETS_PATH,
            $checkAssets,
            $this->filesystem,
            $client,
            self::CDN_URL,
            $signer ?? new Signer(),
            $corsAllowOrigin,
            $fallback,
            $encryptedParameters,
            $timeout,
        );
    }
}
