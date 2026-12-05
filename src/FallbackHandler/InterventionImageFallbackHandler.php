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
use BaBeuloula\CdnPhpBundle\Options;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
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
            $this->supportsAvif($headers) => 'avif',
            $this->supportsWebp($headers) => 'webp',
            default => 'original',
        };

        $safeFile = (string) preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $file);
        $optionsPart = null !== $options ? '_' . sha1($options->buildQuery(false)) : '';
        $cacheKey = $safeFile . $optionsPart . '.' . $formatKey;

        /** @var array{content: string, mimetype: string} $encodedImage */
        $encodedImage = $this->cache->get(
            $cacheKey,
            function (ItemInterface $item) use ($options, $file, $headers): array {
                try {
                    $image = $this->imageManager->read($this->assetsPath . $file);
                } catch (DecoderException $e) {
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

                $encodedImage = match (true) {
                    $this->supportsAvif($headers) => $image->toAvif(),
                    $this->supportsWebp($headers) => $image->toWebp(),
                    default => $image->encodeByPath(),
                };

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
