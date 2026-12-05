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

namespace BaBeuloula\CdnPhpBundle\Tests\Exception;

use BaBeuloula\CdnPhpBundle\Exception\FetchAssetException;
use PHPUnit\Framework\TestCase;

final class FetchAssetExceptionTest extends TestCase
{
    public function testAcceptsMessage(): void
    {
        $exception = new FetchAssetException('fetch failed');
        static::assertSame('fetch failed', $exception->getMessage());
    }

    public function testAcceptsPreviousException(): void
    {
        $previous = new \RuntimeException('original');
        $exception = new FetchAssetException('', 0, $previous);
        static::assertSame($previous, $exception->getPrevious());
    }
}
