<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle\Profiler;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Survos\ForgejoBundle\CachingClient;

/**
 * Records each request a connection sends, outermost, so a cached answer is recorded as a hit and costs no network
 * time. Only the method, URL, status and timing are kept: the token travels in a header and is never read here.
 */
final readonly class RecordingClient implements ClientInterface
{
    /** @param string $mode "cached" for the normal client, "fresh" for ConnectionRegistry::fresh() */
    public function __construct(
        private ClientInterface $inner,
        private ForgejoCallRecorder $recorder,
        private string $connection,
        private string $mode,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $started = hrtime(true);
        $call = ['connection' => $this->connection, 'mode' => $this->mode, 'method' => $request->getMethod(),
            'url' => (string) $request->getUri()->withUserInfo(''), 'status' => null, 'cache' => 'fresh' === $this->mode ? 'bypass' : 'miss', 'duration' => 0.0, 'error' => null];
        try {
            $response = $this->inner->sendRequest($request);
            $call['status'] = $response->getStatusCode();
            if ($response->hasHeader(CachingClient::HIT_HEADER)) {
                $call['cache'] = 'hit';
                $response = $response->withoutHeader(CachingClient::HIT_HEADER);
            } elseif ('GET' !== $call['method']) {
                $call['cache'] = 'write';
            }

            return $response;
        } catch (\Throwable $e) {
            $call['error'] = $e::class;
            throw $e;
        } finally {
            $call['duration'] = (hrtime(true) - $started) / 1e6;
            $this->recorder->add($call);
        }
    }
}
