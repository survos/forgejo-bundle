<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Forgejo\ForgejoClient;
use Survos\Forgejo\Model\LfsObject;
use Survos\ForgejoBundle\ConnectionRegistry;
use Survos\ForgejoBundle\Menu\ForgejoMenuSubscriber;
use Survos\ForgejoBundle\Profiler\ForgejoCallRecorder;
use Survos\ForgejoBundle\Profiler\ForgejoDataCollector;
use Survos\ForgejoBundle\SurvosForgejoBundle;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class BundleTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    /** @param array<string, mixed> $config */
    private function container(array $config, bool $debug = false): ContainerBuilder
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $auth = '';
            foreach ($options['headers'] as $line) {
                str_starts_with(strtolower($line), 'authorization: ') && $auth = substr($line, 15);
            }
            $this->calls[] = $method.' '.$url.('' === $auth ? '' : ' ['.$auth.']');

            return match (true) {
                str_ends_with((string) parse_url($url, PHP_URL_PATH), '/user') => str_contains($url, 'down.test')
                    ? new MockResponse('{"message":"bad token"}', ['http_code' => 401])
                    : new MockResponse('{"id":1,"login":"tac","is_admin":true}'),
                str_contains($url, '/info/lfs/') => new MockResponse('{"objects":[]}'),
                str_ends_with($url, '/repos/bard/gone') => new MockResponse('{"message":"not found"}', ['http_code' => 404]),
                'GET' === $method => new MockResponse('[]', ['response_headers' => ['X-Total-Count' => '0']]),
                default => new MockResponse('{"id":2,"full_name":"bard/new","default_branch":"main"}', ['http_code' => 201]),
            };
        });
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.debug', $debug);
        $builder->set('http_client', $http);
        $builder->set('cache.app', new ArrayAdapter());
        $extension = (new SurvosForgejoBundle())->getContainerExtension();
        self::assertSame('survos_forgejo', $extension->getAlias());
        $extension->load([$config], $builder);
        $builder->setAlias('registry', ConnectionRegistry::class)->setPublic(true);
        foreach ([ForgejoCallRecorder::class, ForgejoDataCollector::class, ForgejoMenuSubscriber::class] as $optional) {
            $builder->has($optional) && $builder->getDefinition($optional)->setPublic(true);
        }
        if ($builder->has(ForgejoClient::class)) {
            $builder->setAlias('client', ForgejoClient::class)->setPublic(true);
            $builder->has(ForgejoClient::class.' $hostedForgejo') && $builder->setAlias('hosted', ForgejoClient::class.' $hostedForgejo')->setPublic(true);
        }
        $builder->compile();

        return $builder;
    }

    private const array TWO = ['default_connection' => 'local', 'connections' => [
        'local' => ['base_uri' => 'http://127.0.0.1:3300', 'web_uri' => 'https://forgejo.test', 'orgs' => ['bard', 'kpa'], 'token' => 'local-token'],
        'hosted' => ['base_uri' => 'https://forge.test', 'token' => 'hosted-token', 'cache_ttl' => 0],
    ]];

    public function testNamedConnectionsAndAutowiringAliases(): void
    {
        $c = $this->container(self::TWO);
        $registry = $c->get('registry');

        self::assertSame(['local', 'hosted'], $registry->names());
        self::assertSame($c->get('client'), $registry->get('local'));
        self::assertSame($c->get('hosted'), $registry->get('hosted'));
        self::assertSame('https://forge.test', $registry->get('hosted')->baseUri());
        self::assertNotSame($registry->get('local'), $registry->fresh('local'));
    }

    public function testCachesReadsDropsThemAfterAWriteAndKeepsTokensApart(): void
    {
        $registry = $this->container(self::TWO)->get('registry');
        $local = $registry->get('local');

        $local->repositories('bard');
        $local->repositories('bard');                    // cached
        $registry->fresh('local')->repositories('bard'); // bypasses the cache
        $local->lfsAvailability('bard', 'twins', [new LfsObject(str_repeat('a', 64), 1)]);
        $local->repositories('bard');                    // still cached: the LFS query is a read
        $local->createRepository('bard', 'new');
        $local->repositories('bard');                    // the write emptied the cache
        $registry->get('hosted')->repositories('bard');
        $registry->get('hosted')->repositories('bard');  // cache_ttl 0

        $list = 'GET http://127.0.0.1:3300/api/v1/orgs/bard/repos?limit=50&page=1 [token local-token]';
        $hosted = 'GET https://forge.test/api/v1/orgs/bard/repos?limit=50&page=1 [token hosted-token]';
        self::assertSame([$list, $list,
            'POST http://127.0.0.1:3300/bard/twins.git/info/lfs/objects/batch [Basic '.base64_encode('token:local-token').']',
            'POST http://127.0.0.1:3300/api/v1/orgs/bard/repos [token local-token]', $list, $hosted, $hosted], $this->calls);
    }

    public function testStatusesReportEachForgeWithoutTokens(): void
    {
        $registry = $this->container(['default_connection' => 'up', 'connections' => [
            'up' => ['base_uri' => 'https://up.test', 'token' => 'abc'],
            'down' => ['base_uri' => 'https://down.test', 'token' => 'xyz'],
        ]])->get('registry');

        $statuses = iterator_to_array($registry->statuses());
        self::assertSame(['ok', 'tac', true], [$statuses['up']['status'], $statuses['up']['login'], $statuses['up']['admin']]);
        self::assertSame(['unauthorized', 'http_401'], [$statuses['down']['status'], $statuses['down']['error']]);
        self::assertStringNotContainsString('xyz', json_encode($statuses));
    }

    public function testUnconfiguredBundleStillCompiles(): void
    {
        self::assertSame([], $this->container([])->get('registry')->names());
    }

    public function testSeveralConnectionsNeedADefault(): void
    {
        $this->expectExceptionMessage('default_connection');
        $this->container(['connections' => self::TWO['connections']]);
    }

    public function testProfilerRecordsHitsMissesAndFreshReadsWithoutTokens(): void
    {
        $c = $this->container(self::TWO, debug: true);
        $registry = $c->get('registry');
        $registry->get('local')->repositories('bard');
        $registry->get('local')->repositories('bard');
        $registry->fresh('local')->repositories('bard');

        $collector = $c->get(ForgejoDataCollector::class);
        $collector->collect(new Request(), new Response());
        self::assertSame(['miss', 'hit', 'bypass'], array_column($collector->getCalls(), 'cache'));
        self::assertSame(1, $collector->getHits());
        self::assertSame(['local' => ['base_uri' => 'http://127.0.0.1:3300', 'web_uri' => 'https://forgejo.test', 'token' => true, 'cache_ttl' => 60],
            'hosted' => ['base_uri' => 'https://forge.test', 'web_uri' => 'https://forge.test', 'token' => true, 'cache_ttl' => 0]], $collector->getConnections());
        self::assertStringNotContainsString('local-token', serialize($collector->getCalls()).serialize($collector->getConnections()));
        self::assertCount(2, $this->calls, 'the hit never reached the network');

        self::assertNull($registry->fresh('local')->repository('bard', 'gone'));
        $collector->collect(new Request(), new Response());
        self::assertSame([1, 0], [$collector->getMissing(), $collector->getErrors()], 'a 404 lookup is not a failure');
    }

    public function testNoProfilerOutsideDebugAndNavbarCanBeTurnedOff(): void
    {
        $c = $this->container(self::TWO);
        self::assertFalse($c->has(ForgejoDataCollector::class));
        self::assertTrue($c->has(ForgejoMenuSubscriber::class), 'tabler-bundle is installed in the monorepo');
        self::assertFalse($this->container(['navbar' => false] + self::TWO)->has(ForgejoMenuSubscriber::class));
        self::assertSame(['local' => ['uri' => 'https://forgejo.test', 'orgs' => ['bard', 'kpa']], 'hosted' => ['uri' => 'https://forge.test', 'orgs' => []]],
            $c->getDefinition(ForgejoMenuSubscriber::class)->getArgument(0));
    }
}
