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

use BaBeuloula\CdnPhpBundle\CdnPhpBundle;
use BaBeuloula\CdnPhpBundle\Proxy;
use BaBeuloula\CdnPhpBundle\Signer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CdnPhpBundleTest extends TestCase
{
    public function testContainerCompilesWithTheBundleServices(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);

        $container->setDefinition(Filesystem::class, new Definition(Filesystem::class));
        $container->setDefinition(HttpClientInterface::class, new Definition(MockHttpClient::class));
        $container->setDefinition(RouterInterface::class, (new Definition(RouterInterface::class))->setSynthetic(true));

        $extension = (new CdnPhpBundle())->getContainerExtension();
        static::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), [
            'proxy' => ['assets_path' => '/assets', 'url' => 'https://cdn.example.com/example.com/'],
            'encrypter' => ['cdn_secret_key' => 'secret'],
            'twig' => ['route_name' => 'cdn', 'route_parameter' => 'file'],
        ]);

        $container->compile();

        static::assertInstanceOf(Proxy::class, $container->get(Proxy::class));
        $signer = $container->get(Signer::class);
        static::assertInstanceOf(Signer::class, $signer);
        static::assertTrue($signer->isCdnSigningEnabled());
        static::assertSame('https://example.com/a.jpg', $signer->resolveSourceUrl('a.jpg'));
    }
}
