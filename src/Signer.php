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

final class Signer
{
    /**
     * @param string $cdnPhpUrl base URL of the CDN requests (`proxy.url`), e.g. `https://cdn.example.com/example.com/`
     * @param array<string, string> $cdnAliases CDN aliases used in `proxy.url` (alias => `domain[/path]`), as in the CDN `SOURCES`
     */
    public function __construct(
        private readonly ?string $secretKey = null,
        private readonly ?string $cdnSecretKey = null,
        private readonly int $cdnExpiresTtl = 3600,
        private readonly string $cdnPhpUrl = '',
        private readonly array $cdnAliases = [],
    ) {
    }

    public function isEnabled(): bool
    {
        return '' !== $this->getSecretKey();
    }

    /**
     * @param string $file the file of the URL (route parameter): a signature is only valid for this file
     */
    public function sign(Options $options, string $file): string
    {
        if (true === $this->isEnabled()) {
            $options = $options->setSignature($this->calcSignature($options, $file));
        }

        return $options->buildQuery();
    }

    /**
     * Never valid without a secret key: an HMAC with an empty key can be computed by anyone.
     */
    public function isValid(Options $options, string $file): bool
    {
        if (false === $this->isEnabled() || false === $options->hasSignature()) {
            return false;
        }

        return hash_equals($this->calcSignature($options, $file), (string) $options->signature);
    }

    /**
     * HMAC-SHA256 of `<file>?<query without signature>`: the file is signed too, so that a signature obtained for one
     * image cannot be reused on another one.
     */
    public function calcSignature(Options $options, string $file): string
    {
        return hash_hmac('sha256', ltrim($file, '/') . '?' . $options->buildQuery(false), $this->getSecretKey());
    }

    public function isCdnSigningEnabled(): bool
    {
        return ($this->cdnSecretKey ?? '') !== '';
    }

    /**
     * Generates expires + sig parameters for a CDN PHP request.
     *
     * The CDN signs the source URL it resolves from the request path (`UriDecoder`) and the query parameters, so the
     * same payload is rebuilt here: `<source_url>:<expires>`, or `<source_url>?<parameters>:<expires>` with the
     * parameters sorted by name and RFC 3986 encoded (cdn-php `UrlSigner::payload()`). `expires` is rounded to the end
     * of the next TTL window: the CDN URL stays the same for a whole window, so caches in front of the CDN (e.g.
     * Cloudflare) can serve it, and it is always valid for at least one TTL.
     *
     * @param array<string, mixed> $params query parameters sent to the CDN (w, h, fm, v, wu…)
     *
     * @return array{expires: int, sig: string}
     */
    public function signCdnRequest(string $file, array $params = []): array
    {
        $ttl = max(1, $this->cdnExpiresTtl);
        $expires = (intdiv(time(), $ttl) + 2) * $ttl;

        unset($params['sig'], $params['expires'], $params['force'], $params['token']);
        ksort($params, \SORT_STRING);
        $query = http_build_query($params, '', '&', \PHP_QUERY_RFC3986);
        $payload = $this->resolveSourceUrl($file) . ('' !== $query ? '?' . $query : '') . ':' . $expires;

        return ['expires' => $expires, 'sig' => hash_hmac('sha256', $payload, (string) $this->cdnSecretKey)];
    }

    /**
     * Same normalisation as cdn-php `UriDecoder::getUri()`: alias in the first segment, then scheme and `www.` at the
     * start only.
     */
    public function resolveSourceUrl(string $file): string
    {
        $basePath = trim((string) parse_url($this->cdnPhpUrl, \PHP_URL_PATH), '/');
        $path = ltrim(('' !== $basePath ? $basePath . '/' : '') . ltrim($file, '/'), '/');

        if (true === str_starts_with($path, '_')) {
            $segment = explode('/', $path)[0];
            $alias = trim($segment, '_');

            if (false === \array_key_exists($alias, $this->cdnAliases)) {
                throw new \LogicException(\sprintf('The CDN alias "%s" used in "%s" is not defined in "cdn_php.encrypter.cdn_aliases": requests cannot be signed.', $alias, $this->cdnPhpUrl));
            }

            $path = $this->cdnAliases[$alias] . substr($path, \strlen($segment));
        }

        $path = (string) preg_replace('#^https?:/{1,2}#i', '', $path);
        $path = (string) preg_replace('#^www\.#i', '', $path);

        return 'https://' . $path;
    }

    private function getSecretKey(): string
    {
        return $this->secretKey ?? '';
    }
}
