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
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class Proxy extends AbstractHandler
{
    private const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'heic'];

    /** Response headers of the CDN that are passed to the browser (any other header is dropped) */
    private const FORWARDED_HEADERS = [
        'last-modified',
        'expires',
        'etag',
        'cache-control',
        'content-type',
        'vary',
        'content-security-policy',
        'x-content-type-options',
        'x-dominant-color',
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
        private readonly bool $encryptedParameters = false,
        private readonly int $timeout = 10,
    ) {
        parent::__construct($assetsPath);
    }

    /**
     * Answers a request of the proxy route: reads the options from the query string, checks their signature when
     * `proxy.encrypted_parameters` is enabled, and forwards the browser headers.
     *
     * @throws AccessDeniedHttpException when the signature is missing or wrong
     * @throws FileNotFoundException
     * @throws FetchAssetException
     */
    public function handleRequest(Request $request, string $file): Response
    {
        $options = Options::fromArray($request->query->all());

        if (true === $this->encryptedParameters && false === $this->signer->isValid($options, $file)) {
            throw new AccessDeniedHttpException('Invalid or missing signature.');
        }

        return $this->response($file, $options, $this->parseHeaders($request));
    }

    /** @param array<string, mixed> $headers */
    public function response(string $file, ?Options $options = null, array $headers = []): Response
    {
        $file = $this->normalizeFile($file);

        if (true === $this->checkAssets && false === $this->exists($file)) {
            throw new FileNotFoundException($file);
        }

        try {
            return $this->fetchFromCdn($file, $options, $headers);
        } catch (TransportExceptionInterface|ServerExceptionInterface $e) {
            // The CDN is unreachable or failing: the fallback handler (if any) takes over
            if ($this->fallbackHandler instanceof FallbackHandlerInterface) {
                return $this->fallbackHandler->response($file, $options, $headers);
            }

            throw new FetchAssetException(previous: $e);
        } catch (ClientExceptionInterface $e) {
            // The CDN refused the request (not found, not allowed, bad signature…): processing it locally instead would
            // bypass the CDN rules and move the image processing load onto the application
            if (Response::HTTP_NOT_FOUND === $e->getResponse()->getStatusCode()) {
                throw new NotFoundHttpException(previous: $e);
            }

            throw new FetchAssetException(previous: $e);
        } catch (\Throwable $e) {
            throw new FetchAssetException(previous: $e);
        }
    }

    /**
     * @param array<string, mixed> $headers
     *
     * @throws \Throwable
     */
    private function fetchFromCdn(string $file, ?Options $options, array $headers): Response
    {
        $cdnOptions = $this->resolveCdnOptions($file, $options, $headers);

        $response = $this->client->request(
            Request::METHOD_GET,
            $this->buildCdnUrl($file, $cdnOptions),
            [
                'headers' => $headers,
                'timeout' => $this->timeout,
            ],
        );

        // 304 is a 3xx: there is no body to copy. Otherwise getHeaders() throws for 4xx and 5xx before anything is
        // sent, so that the caller can still fall back
        $newResponse = Response::HTTP_NOT_MODIFIED === $response->getStatusCode()
            ? new Response(null, Response::HTTP_NOT_MODIFIED)
            : $this->streamedResponse($response);
        $this->copyHeaders($response->getHeaders(false), $newResponse);
        if ($cdnOptions !== $options) {
            // The format was negotiated on Accept: the application URL is the same for every format
            $newResponse->setVary('Accept', false);
        }

        return $newResponse;
    }

    /**
     * Without an explicit format, pick it from the Accept header and send it as `fm`: the CDN URL is then different
     * for each format, so a cache in front of the CDN (e.g. Cloudflare) cannot mix them up.
     *
     * @param array<string, mixed> $headers
     */
    private function resolveCdnOptions(string $file, ?Options $options, array $headers): ?Options
    {
        if (null !== $options?->format || false === $this->isImage($file)) {
            return $options;
        }

        return ($options ?? new Options())->withFormat($this->formatFromAccept($headers));
    }

    private function isImage(string $file): bool
    {
        return true === \in_array(strtolower(pathinfo($file, \PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }

    /** @param array<string, mixed> $headers */
    private function formatFromAccept(array $headers): string
    {
        $accept = \is_string($headers['accept'] ?? null) ? $headers['accept'] : '';

        return match (true) {
            str_contains($accept, 'image/avif') => 'avif',
            str_contains($accept, 'image/webp') => 'webp',
            default => 'jpg',
        };
    }

    private function buildCdnUrl(string $file, ?Options $options): string
    {
        // Encode each segment: `#`, `?`, spaces… in a file name must stay in the path
        $path = implode('/', array_map(rawurlencode(...), explode('/', $file)));
        $params = $options?->toArray(false) ?? [];

        if (true === $this->signer->isCdnSigningEnabled()) {
            // The CDN verifies the URL it receives (the encoded path) and its parameters
            $params = [...$params, ...$this->signer->signCdnRequest($path, $params)];
        }

        $queryParts = http_build_query($params, '', '&', \PHP_QUERY_RFC3986);

        return $this->cdnPhpUrl . $path . ('' !== $queryParts ? '?' . $queryParts : '');
    }

    /**
     * The body is sent to the browser as it arrives instead of being held in memory.
     */
    private function streamedResponse(ResponseInterface $response): StreamedResponse
    {
        $response->getHeaders();
        $client = $this->client;

        return new StreamedResponse(
            static function () use ($client, $response): void {
                foreach ($client->stream($response) as $chunk) {
                    echo $chunk->getContent();
                    flush();
                }
            },
        );
    }

    /** @param array<string, list<string>> $responseHeaders */
    private function copyHeaders(array $responseHeaders, Response $newResponse): void
    {
        foreach (self::FORWARDED_HEADERS as $header) {
            if (true === \array_key_exists($header, $responseHeaders)) {
                $newResponse->headers->set($header, $responseHeaders[$header]);
            }
        }

        // CORS only comes from the bundle configuration, never from the CDN response
        if (null !== $this->corsAllowOrigin) {
            $newResponse->headers->set('Access-Control-Allow-Origin', $this->corsAllowOrigin);
            $newResponse->headers->set('Access-Control-Expose-Headers', 'X-Dominant-Color');
        }

        $newResponse->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
    }

    private function exists(string $file): bool
    {
        return $this->filesystem->exists($this->assetsPath . $file);
    }
}
