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

namespace BaBeuloula\CdnPhpBundle\FallbackHandler;

use BaBeuloula\CdnPhpBundle\AbstractHandler;
use BaBeuloula\CdnPhpBundle\Exception\FileNotFoundException;
use BaBeuloula\CdnPhpBundle\ImageSignature;
use BaBeuloula\CdnPhpBundle\Options;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class InterventionImageFallbackHandler extends AbstractHandler implements FallbackHandlerInterface
{
    private ImageManager $imageManager;

    public function __construct(
        DriverInterface $driver,
        string $assetsPath,
        private readonly CacheInterface $cache,
        private readonly int $cacheLifetime = 60 * 60 * 24 * 14, // 14 days
    ) {
        parent::__construct($assetsPath);

        $this->imageManager = new ImageManager($driver);
    }

    /** @param array<string, mixed> $headers */
    public function response(string $file, ?Options $options = null, array $headers = []): Response
    {
        $file = $this->normalizeFile($file);

        $formatKey = match (true) {
            null !== $options?->format => \in_array($options->format, ['avif', 'webp'], true) ? $options->format : 'original',
            $this->supportsAvif($headers) => 'avif',
            $this->supportsWebp($headers) => 'webp',
            default => 'original',
        };

        // Hash of the file: replacing its special characters would give `a/b.jpg` and `a_b.jpg` the same key
        $optionsPart = null !== $options ? '_' . sha1($options->buildQuery(false)) : '';
        $cacheKey = 'cdn_php_' . sha1($file) . $optionsPart . '.' . $formatKey;

        /** @var array{content: string, mimetype: string} $encodedImage */
        $encodedImage = $this->cache->get(
            $cacheKey,
            function (ItemInterface $item) use ($options, $file, $formatKey): array {
                // Only real images reach the image library (an uploaded `.jpg` can hold SVG or PostScript)
                if (false === ImageSignature::isSupportedFile($this->assetsPath . $file)) {
                    throw new FileNotFoundException($file);
                }

                try {
                    $image = $this->decode($this->assetsPath . $file);
                } catch (\Throwable $e) {
                    // Missing file or not an image (the exception classes differ between Intervention Image 3 and 4)
                    throw new FileNotFoundException($file, previous: $e);
                }

                if (null !== $options?->width && null !== $options->height) {
                    $image->cover($options->width, $options->height);
                } elseif (null !== $options?->width) {
                    $image->scale(width: $options->width);
                } elseif (null !== $options?->height) {
                    $image->scale(height: $options->height);
                }

                $item->expiresAfter($this->cacheLifetime);

                $encodedImage = $this->encode($image, $formatKey, $this->assetsPath . $file);

                return [
                    'content' => $encodedImage->toString(),
                    'mimetype' => $encodedImage->mimetype(),
                ];
            },
        );

        // $headers are the request headers forwarded by the proxy: never send them back
        $response = new Response(
            $encodedImage['content'],
            Response::HTTP_OK,
            [
                'Content-Type' => $encodedImage['mimetype'],
                // The format depends on the Accept request header
                'Vary' => 'Accept',
            ],
        );
        $response->setPublic();
        $response->setMaxAge($this->cacheLifetime);

        return $response;
    }

    /**
     * Intervention Image 4 renamed read() to decodePath().
     */
    private function decode(string $path): ImageInterface
    {
        if (true === method_exists($this->imageManager, 'decodePath')) {
            return $this->imageManager->decodePath($path);
        }

        return $this->imageManager->read($path);
    }

    /**
     * Intervention Image 4 renamed encodeByExtension() / encodeByPath() to encodeUsingFileExtension() /
     * encodeUsingPath().
     */
    private function encode(ImageInterface $image, string $formatKey, string $path): EncodedImageInterface
    {
        if (true === method_exists($image, 'encodeUsingFileExtension')) {
            return 'original' === $formatKey
                ? $image->encodeUsingPath($path)
                : $image->encodeUsingFileExtension($formatKey);
        }

        return 'original' === $formatKey ? $image->encodeByPath() : $image->encodeByExtension($formatKey);
    }

    /** @param array<string, mixed> $headers */
    private function supportsAvif(array $headers): bool
    {
        if (false === \array_key_exists('accept', $headers)) {
            return false;
        }

        return str_contains($headers['accept'], 'image/avif');
    }

    /** @param array<string, mixed> $headers */
    private function supportsWebp(array $headers): bool
    {
        if (false === \array_key_exists('accept', $headers)) {
            return false;
        }

        return str_contains($headers['accept'], 'image/webp');
    }
}
