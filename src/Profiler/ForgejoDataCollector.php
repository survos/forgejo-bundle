<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle\Profiler;

use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The profiler's Forgejo panel: each connection's requests, cache hits and failures. */
final class ForgejoDataCollector extends AbstractDataCollector
{
    /** @param array<string, array{base_uri: string, web_uri: string, token: bool, cache_ttl: int}> $connections */
    public function __construct(
        private readonly ForgejoCallRecorder $recorder,
        private readonly array $connections,
    ) {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $calls = $this->recorder->all();
        // A 404 is how a lookup learns that something is absent (the client returns null), not a failure.
        $failed = static fn (array $c): bool => null !== $c['error'] || (($c['status'] ?? 0) >= 400 && 404 !== $c['status']);
        $this->data = [
            'calls' => $calls,
            'connections' => $this->connections,
            'count' => count($calls),
            'hits' => count(array_filter($calls, static fn (array $c): bool => 'hit' === $c['cache'])),
            'errors' => count(array_filter($calls, $failed)),
            'missing' => count(array_filter($calls, static fn (array $c): bool => 404 === $c['status'])),
            'duration' => array_sum(array_column($calls, 'duration')),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function getCalls(): array
    {
        return $this->data['calls'] ?? [];
    }

    /** @return array<string, array{base_uri: string, web_uri: string, token: bool, cache_ttl: int}> */
    public function getConnections(): array
    {
        return $this->data['connections'] ?? [];
    }

    public function getCount(): int
    {
        return $this->data['count'] ?? 0;
    }

    public function getHits(): int
    {
        return $this->data['hits'] ?? 0;
    }

    public function getErrors(): int
    {
        return $this->data['errors'] ?? 0;
    }

    public function getMissing(): int
    {
        return $this->data['missing'] ?? 0;
    }

    public function getDuration(): float
    {
        return $this->data['duration'] ?? 0.0;
    }

    public function reset(): void
    {
        parent::reset();
        $this->recorder->reset();
    }

    public static function getTemplate(): ?string
    {
        return '@SurvosForgejo/data_collector/forgejo.html.twig';
    }

    public function getName(): string
    {
        return 'survos_forgejo';
    }
}
