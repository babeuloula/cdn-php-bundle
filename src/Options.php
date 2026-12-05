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

final class Options
{
    public const SIGNATURE_KEY = 'signature';
    /** Same limit as cdn-php (`QueryParams::MAX_DIMENSION`) */
    public const MAX_DIMENSION = 5000;

    private const DEFAULT_WIDTH = null;
    private const DEFAULT_HEIGHT = null;
    private const DEFAULT_WATERMARK_URL = null;
    private const DEFAULT_WATERMARK_POSITION = 'center';
    private const DEFAULT_WATERMARK_SCALE = 75;
    private const DEFAULT_WATERMARK_OPACITY = 50;
    private const DEFAULT_SIGNATURE = null;
    private const DEFAULT_VERSION = null;
    private const DEFAULT_FORMAT = null;

    /** Formats accepted by the CDN `fm` parameter (`jpg`, `jpeg` and `png` mean the base format of the source) */
    private const FORMATS = ['avif', 'webp', 'jpg', 'jpeg', 'png'];

    public readonly ?int $width;
    public readonly ?int $height;
    public readonly int $watermarkScale;
    public readonly int $watermarkOpacity;

    /**
     * Dimensions are kept within 1..MAX_DIMENSION (a value of 0 or less means "not set"), the watermark scale and
     * opacity within 0..100: the options come from the request, and the fallback handler resizes with them.
     */
    public function __construct(
        ?int $width = self::DEFAULT_WIDTH,
        ?int $height = self::DEFAULT_HEIGHT,
        public readonly ?string $watermarkUrl = self::DEFAULT_WATERMARK_URL,
        public readonly string $watermarkGravity = self::DEFAULT_WATERMARK_POSITION,
        int $watermarkScale = self::DEFAULT_WATERMARK_SCALE,
        int $watermarkOpacity = self::DEFAULT_WATERMARK_OPACITY,
        public readonly ?string $signature = self::DEFAULT_SIGNATURE,
        public readonly ?string $version = self::DEFAULT_VERSION,
        public readonly ?string $format = self::DEFAULT_FORMAT,
    ) {
        $this->width = self::dimension($width);
        $this->height = self::dimension($height);
        $this->watermarkScale = max(0, min(100, $watermarkScale));
        $this->watermarkOpacity = max(0, min(100, $watermarkOpacity));
    }

    /** @param array<int|string, mixed> $options */
    public static function fromArray(array $options): self
    {
        $width = $options['width'] ?? $options['w'] ?? null;
        $height = $options['height'] ?? $options['h'] ?? null;

        return new self(
            null !== $width ? (int) $width : self::DEFAULT_WIDTH,
            null !== $height ? (int) $height : self::DEFAULT_HEIGHT,
            $options['watermarkUrl'] ?? $options['wu'] ?? $options['wat_url'] ?? self::DEFAULT_WATERMARK_URL,
            $options['watermarkPosition'] ?? $options['wp'] ?? $options['wat_position'] ?? self::DEFAULT_WATERMARK_POSITION,
            (int) ($options['watermarkScale'] ?? $options['ws'] ?? $options['wat_scale'] ?? self::DEFAULT_WATERMARK_SCALE),
            (int) ($options['watermarkOpacity'] ?? $options['wo'] ?? $options['wat_opacity'] ?? self::DEFAULT_WATERMARK_OPACITY),
            $options[self::SIGNATURE_KEY] ?? self::DEFAULT_SIGNATURE,
            $options['version'] ?? $options['v'] ?? self::DEFAULT_VERSION,
            self::normalizeFormat($options['format'] ?? $options['fm'] ?? self::DEFAULT_FORMAT),
        );
    }

    public static function normalizeFormat(mixed $format): ?string
    {
        $format = strtolower(trim(\is_string($format) ? $format : ''));

        return true === \in_array($format, self::FORMATS, true) ? $format : null;
    }

    private static function dimension(?int $value): ?int
    {
        return (null === $value || $value <= 0) ? null : min($value, self::MAX_DIMENSION);
    }

    public function buildQuery(bool $withSignature = true): string
    {
        return http_build_query($this->toArray($withSignature));
    }

    /** @return array<string, mixed> */
    public function toArray(bool $withSignature = true): array
    {
        $options = [
            'w' => $this->width,
            'h' => $this->height,
            'v' => $this->version,
            'fm' => $this->format,
        ];

        if (true === $withSignature) {
            $options[self::SIGNATURE_KEY] = $this->signature;
        }

        if (true === \is_string($this->watermarkUrl)) {
            $options = array_merge(
                $options,
                [
                    'wu' => $this->watermarkUrl,
                    'wp' => $this->watermarkGravity,
                    'ws' => $this->watermarkScale,
                    'wo' => $this->watermarkOpacity,
                ],
            );
        }

        return array_filter($options);
    }

    public function withFormat(?string $format): self
    {
        return new self(
            $this->width,
            $this->height,
            $this->watermarkUrl,
            $this->watermarkGravity,
            $this->watermarkScale,
            $this->watermarkOpacity,
            $this->signature,
            $this->version,
            self::normalizeFormat($format),
        );
    }

    public function hasSignature(): bool
    {
        return true === \is_string($this->signature);
    }

    public function setSignature(string $signature): self
    {
        return self::fromArray(
            array_merge(
                $this->toArray(),
                [self::SIGNATURE_KEY => $signature],
            )
        );
    }
}
