<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle\Command;

use Survos\ForgejoBundle\ConnectionRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Check each configured forge: reachable, and whose token. Never prints a token. */
#[AsCommand('forgejo:status', 'Show each configured Forgejo connection and the account its token belongs to')]
final readonly class ForgejoStatusCommand
{
    public function __construct(private ConnectionRegistry $forges)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $rows = [];
        $failed = 0;
        foreach ($this->forges->statuses() as $name => $s) {
            $failed += 'ok' === $s['status'] ? 0 : 1;
            $rows[] = [$name, $s['baseUri'], $s['token'] ? 'set' : 'none', $s['status'], $s['login'] ?? '', null === $s['admin'] ? '' : ($s['admin'] ? 'yes' : 'no'), $s['error'] ?? ''];
        }
        if ([] === $rows) {
            $io->warning('No connections: configure survos_forgejo.connections.');

            return 1;
        }
        $io->table(['Connection', 'URL', 'Token', 'Status', 'User', 'Admin', 'Error'], $rows);

        return $failed ? 1 : 0;
    }
}
