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

namespace BaBeuloula\CdnPhpBundle\Tests\FallbackHandler;

use BaBeuloula\CdnPhpBundle\Exception\FileNotFoundException;
use BaBeuloula\CdnPhpBundle\FallbackHandler\InterventionImageFallbackHandler;
use BaBeuloula\CdnPhpBundle\Options;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

final class InterventionImageFallbackHandlerTest extends TestCase
{
    private const FIXTURES_PATH = __DIR__ . '/../Fixtures/';

    public function testFormatKeyIsAvifWhenAcceptContainsAvif(): void
    {
        $key = $this->makeCacheCapturingKey(['accept' => 'image/avif,image/webp']);
        static::assertStringEndsWith('.avif', $key);
    }

    public function testFormatKeyIsWebpWhenAcceptContainsWebp(): void
    {
        $key = $this->makeCacheCapturingKey(['accept' => 'image/webp']);
        static::assertStringEndsWith('.webp', $key);
    }

    public function testFormatKeyIsOriginalWhenNoAcceptHeader(): void
    {
        $key = $this->makeCacheCapturingKey([]);
        static::assertStringEndsWith('.original', $key);
    }

    public function testFormatKeyIsAvifOverWebpWhenBothAccepted(): void
    {
        $key = $this->makeCacheCapturingKey(['accept' => 'image/avif,image/webp,image/*']);
        static::assertStringEndsWith('.avif', $key);
    }

    public function testExplicitFormatOverridesTheAcceptHeader(): void
    {
        $key = $this->makeCacheCapturingKey(['accept' => 'image/avif,image/webp'], new Options(format: 'webp'));
        static::assertStringEndsWith('.webp', $key);

        $key = $this->makeCacheCapturingKey(['accept' => 'image/avif,image/webp'], new Options(format: 'jpg'));
        static::assertStringEndsWith('.original', $key);
    }

    public function testCacheKeyIncludesFile(): void
    {
        $key = $this->makeCacheCapturingKey([]);
        static::assertStringContainsString(sha1('test.png'), $key);
    }

    public function testCacheKeysOfFilesWithSimilarNamesDiffer(): void
    {
        static::assertNotSame(
            $this->makeCacheCapturingKey([], file: 'a/b.png'),
            $this->makeCacheCapturingKey([], file: 'a_b.png'),
        );
    }

    public function testCacheKeyDiffersForDifferentOptions(): void
    {
        $keyA = $this->makeCacheCapturingKey([], new Options(200));
        $keyB = $this->makeCacheCapturingKey([], new Options(300));

        static::assertNotSame($keyA, $keyB);
    }

    public function testCacheKeyDiffersForDifferentFormats(): void
    {
        $keyAvif = $this->makeCacheCapturingKey(['accept' => 'image/avif']);
        $keyWebp = $this->makeCacheCapturingKey(['accept' => 'image/webp']);
        $keyOrig = $this->makeCacheCapturingKey([]);

        static::assertNotSame($keyAvif, $keyWebp);
        static::assertNotSame($keyAvif, $keyOrig);
        static::assertNotSame($keyWebp, $keyOrig);
    }

    #[RequiresPhpExtension('gd')]
    public function testCacheMissProcessesImageAndReturnsResponse(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png');

        static::assertSame(200, $response->getStatusCode());
        static::assertNotEmpty($response->getContent());
    }

    #[RequiresPhpExtension('gd')]
    public function testCacheHitSkipsProcessingAndReturnsResponse(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $cache = new ArrayAdapter();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, $cache);

        // First call populates cache
        $handler->response('test.png');

        // Second call should hit the cache (same result, no re-processing)
        $response = $handler->response('test.png');
        static::assertSame(200, $response->getStatusCode());
    }

    #[RequiresPhpExtension('gd')]
    public function testResponseSetsCorrectContentType(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png');

        static::assertNotEmpty($response->headers->get('Content-Type'));
    }

    #[RequiresPhpExtension('gd')]
    public function testResponseContentTypeReplacesPassedHeaders(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png', null, ['content-type' => 'wrong/type']);
        $contentType = $response->headers->get('Content-Type');

        static::assertNotNull($contentType);
        static::assertNotSame('wrong/type', $contentType);
    }

    #[RequiresPhpExtension('gd')]
    public function testRequestHeadersAreNotSentBack(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter(), 3600);

        $response = $handler->response(
            'test.png',
            null,
            ['accept' => 'image/png', 'user-agent' => 'Mozilla/5.0', 'accept-language' => 'fr'],
        );

        static::assertFalse($response->headers->has('user-agent'));
        static::assertFalse($response->headers->has('accept-language'));
        static::assertFalse($response->headers->has('accept'));
        static::assertSame('Accept', $response->headers->get('Vary'));
        static::assertTrue($response->headers->getCacheControlDirective('public'));
        static::assertSame('3600', (string) $response->headers->getCacheControlDirective('max-age'));
    }

    #[RequiresPhpExtension('gd')]
    public function testDecoderExceptionThrowsFileNotFoundException(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $this->expectException(FileNotFoundException::class);
        $handler->response('nonexistent-file-that-does-not-exist.jpg');
    }

    #[RequiresPhpExtension('gd')]
    public function testFileThatIsNotAnImageIsNeverDecoded(): void
    {
        $directory = sys_get_temp_dir() . '/cdn-php-bundle-' . uniqid();
        mkdir($directory);
        file_put_contents($directory . '/disguised.png', '<svg xmlns="http://www.w3.org/2000/svg"><image href="text:/etc/passwd"/></svg>');

        $handler = new InterventionImageFallbackHandler(new \Intervention\Image\Drivers\Gd\Driver(), $directory, new ArrayAdapter());

        try {
            $this->expectException(FileNotFoundException::class);
            $handler->response('disguised.png');
        } finally {
            unlink($directory . '/disguised.png');
            rmdir($directory);
        }
    }

    #[RequiresPhpExtension('gd')]
    public function testBothDimensionsUsesCover(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png', new Options(5, 5));
        static::assertSame(200, $response->getStatusCode());
    }

    #[RequiresPhpExtension('gd')]
    public function testWidthOnlyScalesImage(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png', new Options(5));
        static::assertSame(200, $response->getStatusCode());
    }

    #[RequiresPhpExtension('gd')]
    public function testHeightOnlyScalesImage(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png', new Options(null, 5));
        static::assertSame(200, $response->getStatusCode());
    }

    #[RequiresPhpExtension('gd')]
    public function testWebpEncodingWhenAccepted(): void
    {
        $driver = new \Intervention\Image\Drivers\Gd\Driver();
        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, new ArrayAdapter());

        $response = $handler->response('test.png', null, ['accept' => 'image/webp']);
        static::assertSame('image/webp', $response->headers->get('Content-Type'));
    }

    /** @param array<string, mixed> $headers */
    private function makeCacheCapturingKey(array $headers, ?Options $options = null, string $file = 'test.png'): string
    {
        /** @var DriverInterface&MockObject $driver */
        $driver = $this->createMock(DriverInterface::class);
        /** @var CacheInterface&MockObject $cache */
        $cache = $this->createMock(CacheInterface::class);

        $capturedKey = '';
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$capturedKey): array {
                    $capturedKey = $key;

                    return ['content' => '', 'mimetype' => 'image/png'];
                }
            );

        $handler = new InterventionImageFallbackHandler($driver, self::FIXTURES_PATH, $cache);
        $handler->response($file, $options, $headers);

        return $capturedKey;
    }
}
