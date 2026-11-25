<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusApiCatalog;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * RFC 9727 API catalog and the Link headers that advertise it.
 */
final class KohSyliusApiCatalogBundle extends AbstractBundle
{
    protected string $extensionAlias = 'koh_api_catalog';

    /** config/ sits at the package root, not under src/. */
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('link_headers')
                    ->defaultTrue()
                    ->info('Advertise the catalog through Link headers on HTML pages (RFC 9727 §3).')
                ->end()
                ->integerNode('ttl')
                    ->defaultValue(3600)
                    ->info('How long the assembled Link header line is cached, per channel and locale.')
                ->end()
                ->arrayNode('ai_catalog')
                    ->addDefaultsIfNotSet()
                    ->info('AI Catalog / ARD manifest at /.well-known/ard.json and /.well-known/ai-catalog.json.')
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->arrayNode('representative_queries')
                            ->info('ARD representativeQueries per entry key (mcp, a2a, ucp, acp, poppy, api-catalog, llms, skill:<id>); %shop% is the channel name. Replaces the default for that key.')
                            ->useAttributeAsKey('key')
                            ->arrayPrototype()->scalarPrototype()->end()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->setParameter('koh_api_catalog.link_headers', (bool) ($config['link_headers'] ?? true));
        $builder->setParameter('koh_api_catalog.ttl', (int) ($config['ttl'] ?? 3600));

        $ai = \is_array($config['ai_catalog'] ?? null) ? $config['ai_catalog'] : [];
        $builder->setParameter('koh_api_catalog.ai_catalog.enabled', (bool) ($ai['enabled'] ?? true));
        $builder->setParameter('koh_api_catalog.ai_catalog.representative_queries', $ai['representative_queries'] ?? []);

        $container->import('../config/services.php');
    }
}
