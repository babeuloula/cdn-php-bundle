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

use BaBeuloula\CdnPhpBundle\Twig\Extension\ProxyExtension;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class CdnPhpBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        /** @var ArrayNodeDefinition $treeBuilder */
        $treeBuilder = $definition->rootNode();

        $treeBuilder
            ->children()
                ->arrayNode('proxy')->isRequired()
                    ->children()
                        ->scalarNode('assets_path')->isRequired()->end()
                        ->scalarNode('url')->isRequired()->end()
                        ->booleanNode('check_assets')->defaultTrue()->end()
                        ->booleanNode('encrypted_parameters')->defaultFalse()->end()
                        ->scalarNode('cors_allow_origin')->defaultValue('*')->end()
                        ->integerNode('timeout')->defaultValue(10)->min(1)
                            ->info('Seconds to wait for CDN PHP: a slow CDN holds a PHP worker of your application meanwhile')
                        ->end()
                    ->end()
                ->end() // proxy
                ->arrayNode('encrypter')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('secret_key')->defaultNull()->end()
                        ->scalarNode('cdn_secret_key')->defaultNull()->end()
                        ->integerNode('cdn_expires_ttl')->defaultValue(3600)->min(1)->end()
                        ->arrayNode('cdn_aliases')
                            ->info('CDN aliases used in proxy.url (alias => domain[/path]), as configured in the CDN SOURCES')
                            ->useAttributeAsKey('alias')
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end() // encrypter
                ->arrayNode('twig')->isRequired()
                    ->children()
                        ->scalarNode('route_name')->isRequired()->end()
                        ->scalarNode('route_parameter')->isRequired()->end()
                    ->end()
                ->end() // twig
            ->end()
            ->validate()
                // Without the key, URLs would silently be generated and accepted unsigned
                ->ifTrue(static fn (array $config): bool => true === $config['proxy']['encrypted_parameters'] && '' === (string) ($config['encrypter']['secret_key'] ?? ''))
                ->thenInvalid('"cdn_php.proxy.encrypted_parameters" requires "cdn_php.encrypter.secret_key".')
            ->end();
    }

    /** @param array<string, mixed> $config */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.yaml');

        $container->services()
            ->get(Proxy::class)
                ->public()
                ->arg('$assetsPath', $config['proxy']['assets_path'])
                ->arg('$checkAssets', $config['proxy']['check_assets'])
                ->arg('$cdnPhpUrl', $config['proxy']['url'])
                ->arg('$corsAllowOrigin', $config['proxy']['cors_allow_origin'])
                ->arg('$encryptedParameters', $config['proxy']['encrypted_parameters'])
                ->arg('$timeout', $config['proxy']['timeout']);

        $container->services()
            ->get(Signer::class)
                ->public()
                ->arg('$secretKey', $config['encrypter']['secret_key'])
                ->arg('$cdnSecretKey', $config['encrypter']['cdn_secret_key'])
                ->arg('$cdnExpiresTtl', $config['encrypter']['cdn_expires_ttl'])
                ->arg('$cdnPhpUrl', $config['proxy']['url'])
                ->arg('$cdnAliases', $config['encrypter']['cdn_aliases']);

        $container->services()
            ->get(ProxyExtension::class)
                ->arg('$routeName', $config['twig']['route_name'])
                ->arg('$routeParameter', $config['twig']['route_parameter'])
                ->arg('$encryptedParameters', $config['proxy']['encrypted_parameters']);
    }
}
