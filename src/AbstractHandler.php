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

use BaBeuloula\CdnPhpBundle\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class AbstractHandler
{
    protected string $assetsPath;

    /** @param array<string, mixed> $headers */
    abstract public function response(string $file, ?Options $options = null, array $headers = []): Response;

    public function __construct(
        string $assetsPath,
    ) {
        $this->assetsPath = rtrim($assetsPath, '/') . '/';
    }

    /** @return array<string, mixed> */
    public function parseHeaders(Request $request): array
    {
        $requestedHeaders = [
            'accept-language',
            'accept',
            'user-agent',
            // Conditional requests: CDN PHP answers 304 Not Modified when the browser already has the image
            'if-none-match',
            'if-modified-since',
        ];

        $headers = [];

        foreach ($requestedHeaders as $header) {
            if (true === $request->headers->has($header)) {
                $headers[$header] = $request->headers->get($header, '');
            }
        }

        return $headers;
    }

    /**
     * @throws FileNotFoundException when the path tries to leave the assets directory
     */
    protected function normalizeFile(string $file): string
    {
        $file = ltrim($file, '/');

        // The file comes from the request (route parameter): `..` segments would read outside the assets path
        if (true === str_contains($file, "\0") || true === \in_array('..', preg_split('#[/\\\\]#', $file) ?: [], true)) {
            throw new FileNotFoundException($file);
        }

        return $file;
    }
}
