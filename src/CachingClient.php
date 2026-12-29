<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Cache successful Forgejo GETs for one connection, keyed by URL and a hash of the credentials, so two tokens never
 * share an answer. Any successful write through this connection drops every cached read for it. The LFS batch query
 * is a read: it is neither cached nor treated as a write. Writes made elsewhere (a git push, the web UI) are not
 * seen until the TTL runs out, so keep the TTL short and read through ConnectionRegistry::fresh() when it matters.
 */
final readonly class CachingClient implements ClientInterface
{
    /** Set on an answer served from the cache, for the profiler; RecordingClient removes it. */
    public const string HIT_HEADER = 'X-Survos-Forgejo-Cache';

    /** Headers a cached answer needs to keep: paging and content type. */
    private const array KEEP = ['Content-Type', 'X-Total-Count'];

    public function __construct(
        private ClientInterface $inner,
        private CacheItemPoolInterface $pool,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private string $connection,
        private int $ttl,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (0 === $this->ttl) {
            return $this->inner->sendRequest($request);
        }
        if ('GET' !== $request->getMethod()) {
            $response = $this->inner->sendRequest($request);
            if ($response->getStatusCode() < 300 && !str_ends_with($request->getUri()->getPath(), '/info/lfs/objects/batch')) {
                $this->pool->deleteItem($this->generationKey());   // every read cached so far is now stale
            }

            return $response;
        }

        $item = $this->pool->getItem($this->key($request));
        if ($item->isHit()) {
            ['body' => $body, 'headers' => $headers] = $item->get();
            $response = $this->responses->createResponse(200)->withBody($this->streams->createStream($body))->withHeader(self::HIT_HEADER, 'hit');
            foreach ($headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }

            return $response;
        }

        $response = $this->inner->sendRequest($request);
        if (200 !== $response->getStatusCode() || str_contains(strtolower($response->getHeaderLine('Cache-Control')), 'no-store')) {
            return $response;
        }
        $body = (string) $response->getBody();
        $headers = [];
        foreach (self::KEEP as $name) {
            if ($response->hasHeader($name)) {
                $headers[$name] = $response->getHeaderLine($name);
            }
        }
        $this->pool->save($item->set(['body' => $body, 'headers' => $headers])->expiresAfter($this->ttl));

        return $response->withBody($this->streams->createStream($body));
    }

    private function key(RequestInterface $request): string
    {
        return 'forgejo.'.hash('sha256', implode("\0", [$this->connection, $this->generation(), (string) $request->getUri(),
            hash('sha256', $request->getHeaderLine('Authorization'))]));
    }

    /** A per-connection counter: bumping it (by deleting it) orphans every key built with the old value. */
    private function generation(): string
    {
        $item = $this->pool->getItem($this->generationKey());
        if ($item->isHit()) {
            return (string) $item->get();
        }
        $this->pool->save($item->set($generation = bin2hex(random_bytes(8))));

        return $generation;
    }

    private function generationKey(): string
    {
        return 'forgejo.generation.'.hash('sha256', $this->connection);
    }
}
