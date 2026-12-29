<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle;

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Message\ResponseFactoryInterface;
use Survos\Forgejo\ForgejoClient;
use Survos\ForgejoBundle\Menu\ForgejoMenuSubscriber;
use Survos\ForgejoBundle\Profiler\ForgejoCallRecorder;
use Survos\ForgejoBundle\Profiler\ForgejoDataCollector;
use Survos\ForgejoBundle\Profiler\RecordingClient;
use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Survos\MenuBundle\Attribute\AsMenuListener;
use Survos\TablerBundle\Menu\MenuBuilderTrait;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\Psr18Client;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;

/**
 * One ForgejoClient per configured forge:
 *
 *     survos_forgejo:
 *         default_connection: local
 *         connections:
 *             local:  { base_uri: '%env(FORGE_URL)%', token: '%env(default::FORGE_TOKEN)%' }
 *             hosted: { base_uri: '%env(FORGE_PUBLIC_URL)%', token: '%env(default::FORGE_PUBLIC_TOKEN)%', cache_ttl: 0 }
 *
 * Autowire ForgejoClient for the default connection, `ForgejoClient $hostedForgejo` for a named one, or
 * ConnectionRegistry for all of them.
 */
#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosForgejoBundle extends AbstractSurvosBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->scalarNode('admin_role')->defaultValue('ROLE_ADMIN')->info('Who sees the Forgejo dropdown in the admin navbar outside debug mode (with survos/tabler-bundle).')->end()
            ->booleanNode('navbar')->defaultTrue()->info('Add the Forgejo dropdown to the admin navbar when survos/tabler-bundle is installed.')->end()
            ->scalarNode('default_connection')->defaultNull()->info('Connection autowired as ForgejoClient; required with more than one.')->end()
            ->arrayNode('connections')->useAttributeAsKey('name')
                ->arrayPrototype()->children()
                    ->scalarNode('base_uri')->isRequired()->cannotBeEmpty()->info('The forge root, such as %env(FORGE_URL)%; /api/v1 is added.')->end()
                    ->scalarNode('web_uri')->defaultNull()->info('Where people open this forge in a browser, when that differs from base_uri (such as a local proxy name). Defaults to base_uri.')->end()
                    ->arrayNode('orgs')->scalarPrototype()->end()->defaultValue([])->info('Organizations this app works in, such as [bard]: shortcuts in the navbar dropdown, built from config without an API call.')->end()
                    ->scalarNode('token')->defaultNull()->info('Access token, from an env var such as %env(default::FORGE_TOKEN)%. Null reads public resources only.')->end()
                    ->integerNode('cache_ttl')->min(0)->defaultValue(60)->info('Seconds to keep successful GETs in cache.app; 0 disables caching.')->end()
                    ->integerNode('timeout')->min(1)->defaultValue(20)->end()
                    ->integerNode('page_size')->min(1)->max(ForgejoClient::MAX_PAGE_SIZE)->defaultValue(ForgejoClient::MAX_PAGE_SIZE)->end()
                ->end()->end()
            ->end()
        ->end();
    }

    /** @param array{admin_role: string, navbar: bool, default_connection: ?string, connections: array<string, array{base_uri: string, web_uri: ?string, orgs: list<string>, token: ?string, cache_ttl: int, timeout: int, page_size: int}>} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $connections = $config['connections'];
        if ([] === $connections) {
            // Installed but not configured: forgejo:status says so instead of the container failing.
            $container->services()->set(ConnectionRegistry::class)->args([service_locator([]), service_locator([])]);

            return;
        }
        $default = $config['default_connection'] ?? (1 === count($connections) ? array_key_first($connections) : null);
        if (null === $default || !isset($connections[$default])) {
            throw new \InvalidArgumentException('Set survos_forgejo.default_connection to one of: '.implode(', ', array_keys($connections)).'.');
        }

        $services = $container->services();
        // Only cached answers need building; Symfony's Psr18Client creates requests and streams but not responses.
        $services->set('survos_forgejo.response_factory', ResponseFactoryInterface::class)
            ->factory([Psr17FactoryDiscovery::class, 'findResponseFactory']);
        // Profiler panel, debug only: a recorder outside each client, so cache hits are visible and cost nothing.
        $profile = $builder->hasParameter('kernel.debug') && $builder->getParameter('kernel.debug')
            && class_exists(AbstractDataCollector::class);
        if ($profile) {
            $services->set(ForgejoCallRecorder::class)->tag('kernel.reset', ['method' => 'reset']);
            $services->set(ForgejoDataCollector::class)
                ->args([service(ForgejoCallRecorder::class), array_map(static fn (array $c): array => [
                    'base_uri' => $c['base_uri'], 'web_uri' => $c['web_uri'] ?? $c['base_uri'], 'token' => null !== $c['token'] && '' !== $c['token'], 'cache_ttl' => $c['cache_ttl']], $connections)])
                ->tag('data_collector', ['template' => '@SurvosForgejo/data_collector/forgejo.html.twig', 'id' => 'survos_forgejo']);
        }
        $clients = $fresh = [];
        foreach ($connections as $name => $c) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
                throw new \InvalidArgumentException(sprintf('Forgejo connection names are lowercase identifiers, not "%s".', $name));
            }
            $id = 'survos_forgejo.'.$name;
            $services->set($id.'.transport', Psr18Client::class)
                ->args([service('http_client')])
                ->call('withOptions', [['timeout' => $c['timeout'], 'max_redirects' => 0]], true);
            $services->set($id.'.cache', CachingClient::class)
                ->args([service($id.'.transport'), service('cache.app'), service('survos_forgejo.response_factory'), service($id.'.transport'), $name, $c['cache_ttl']]);
            foreach (['' => $id.'.cache', '.fresh' => $id.'.transport'] as $suffix => $http) {
                if ($profile) {
                    $services->set($id.$suffix.'.recorded', RecordingClient::class)
                        ->args([service($http), service(ForgejoCallRecorder::class), $name, '' === $suffix ? 'cached' : 'fresh']);
                    $http = $id.$suffix.'.recorded';
                }
                $services->set($id.$suffix, ForgejoClient::class)
                    ->args([service($http), $c['base_uri'], $c['token'], service($id.'.transport'), service($id.'.transport'), $c['page_size']]);
            }
            $services->alias(ForgejoClient::class.' $'.lcfirst(str_replace('_', '', ucwords($name, '_'))).'Forgejo', $id);
            $clients[$name] = service($id);
            $fresh[$name] = service($id.'.fresh');
        }
        $services->alias(ForgejoClient::class, 'survos_forgejo.'.$default);
        $services->set(ConnectionRegistry::class)->args([service_locator($clients), service_locator($fresh)]);

        if ($config['navbar'] && trait_exists(MenuBuilderTrait::class) && class_exists(AsMenuListener::class)) {
            $services->set(ForgejoMenuSubscriber::class)
                ->args([array_map(static fn (array $c): array => ['uri' => $c['web_uri'] ?? $c['base_uri'], 'orgs' => array_values($c['orgs'])], $connections), $config['admin_role'],
                    service('security.authorization_checker')->nullOnInvalid(), $builder->hasParameter('kernel.debug') && $builder->getParameter('kernel.debug')])
                ->autoconfigure();
        }
    }
}
