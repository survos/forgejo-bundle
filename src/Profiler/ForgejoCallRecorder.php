<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle\Profiler;

use Symfony\Contracts\Service\ResetInterface;

/** The Forgejo requests of one request or command, from every connection. Debug only. Holds no tokens. */
final class ForgejoCallRecorder implements ResetInterface
{
    /** @var list<array{connection: string, mode: string, method: string, url: string, status: ?int, cache: string, duration: float, error: ?string}> */
    private array $calls = [];

    /** @param array{connection: string, mode: string, method: string, url: string, status: ?int, cache: string, duration: float, error: ?string} $call */
    public function add(array $call): void
    {
        $this->calls[] = $call;
    }

    /** @return list<array{connection: string, mode: string, method: string, url: string, status: ?int, cache: string, duration: float, error: ?string}> */
    public function all(): array
    {
        return $this->calls;
    }

    public function reset(): void
    {
        $this->calls = [];
    }
}
