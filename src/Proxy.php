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

use BaBeuloula\CdnPhpBundle\Exception\FetchAssetException;
use BaBeuloula\CdnPhpBundle\Exception\FileNotFoundException;
use BaBeuloula\CdnPhpBundle\FallbackHandler\FallbackHandlerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Proxy extends AbstractHandler
{
    private const STANDARD_HEADERS = [
        'last-modified',
        'expires',
        'etag',
        'cache-control',
        'content-type',
        'vary',
    ];

    public function __construct(
        string $assetsPath,
        private readonly bool $checkAssets,
        private readonly Filesystem $filesystem,
        private readonly HttpClientInterface $client,
        private readonly string $cdnPhpUrl,
        private readonly Signer $signer,
        private readonly ?string $corsAllowOrigin = null,
        private readonly ?FallbackHandlerInterface $fallbackHandler = null,
    ) {
        parent::__construct($assetsPath);
    }

    /** @param array<string, mixed> $headers */
    public function response(string $file, ?Options $options = null, array $headers = []): Response
    {
        $file = $this->normalizeFile($file);

        if (true === $this->checkAssets && false === $this->exists($file)) {
            throw new FileNotFoundException($file);
        }

        try {
            $response = $this->client->request(
                Request::METHOD_GET,
                $this->buildCdnUrl($file, $options),
                [
                    'headers' => $headers,
                    'timeout' => 25,
                ],
            );

            // 304 is a 3xx: getContent() would throw, and there is no body to copy
            $newResponse = Response::HTTP_NOT_MODIFIED === $response->getStatusCode()
                ? new Response(null, Response::HTTP_NOT_MODIFIED)
                : new Response($response->getContent());
            $this->copyHeaders($response->getHeaders(false), $newResponse);
        } catch (\Throwable $e) {
            if ($this->fallbackHandler instanceof FallbackHandlerInterface) {
                return $this->fallbackHandler->response($file, $options, $headers);
            }

            if (Response::HTTP_NOT_FOUND === $e->getCode()) {
                throw new NotFoundHttpException(previous: $e);
            }

            throw new FetchAssetException(previous: $e);
        }

        return $newResponse;
    }

    private function buildCdnUrl(string $file, ?Options $options): string
    {
        // Encode each segment: `#`, `?`, spaces… in a file name must stay in the path
        $path = implode('/', array_map(rawurlencode(...), explode('/', $file)));
        $queryParts = $options?->buildQuery(false) ?? '';

        if (true === $this->signer->isCdnSigningEnabled()) {
            // The CDN verifies the URL it receives, i.e. the encoded path
            $signatureQuery = http_build_query($this->signer->signCdnRequest($path));
            $queryParts = '' !== $queryParts ? $queryParts . '&' . $signatureQuery : $signatureQuery;
        }

        return $this->cdnPhpUrl . $path . ('' !== $queryParts ? '?' . $queryParts : '');
    }

    /** @param array<string, list<string>> $responseHeaders */
    private function copyHeaders(array $responseHeaders, Response $newResponse): void
    {
        foreach (self::STANDARD_HEADERS as $header) {
            if (true === \array_key_exists($header, $responseHeaders)) {
                $newResponse->headers->set($header, $responseHeaders[$header]);
            }
        }

        foreach ($responseHeaders as $header => $values) {
            if (true === str_starts_with($header, 'x-')
                || true === str_starts_with($header, 'cf-')
                || true === str_starts_with($header, 'access-control-')
            ) {
                $newResponse->headers->set($header, $values);
            }
        }

        if (null !== $this->corsAllowOrigin) {
            $newResponse->headers->set('Access-Control-Allow-Origin', $this->corsAllowOrigin);
        }

        $newResponse->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
    }

    private function exists(string $file): bool
    {
        return $this->filesystem->exists($this->assetsPath . $file);
    }
}
