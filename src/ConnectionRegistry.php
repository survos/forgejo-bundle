<?php

declare(strict_types=1);

namespace Survos\ForgejoBundle;

use Psr\Http\Client\ClientExceptionInterface;
use Survos\Forgejo\Exception\AuthenticationException;
use Survos\Forgejo\Exception\ForgejoException;
use Survos\Forgejo\ForgejoClient;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The configured forges by name, such as "local" and "hosted".
 *
 * @implements \IteratorAggregate<string, ForgejoClient>
 */
final readonly class ConnectionRegistry implements \IteratorAggregate
{
    public function __construct(
        private ServiceProviderInterface $clients,
        private ServiceProviderInterface $fresh,
    ) {
    }

    /** A client whose GETs may come from the connection's cache. */
    public function get(string $name): ForgejoClient
    {
        if (!$this->clients->has($name)) {
            throw new \InvalidArgumentException(sprintf('No Forgejo connection "%s"; configured: %s.', $name, implode(', ', $this->names())));
        }

        return $this->clients->get($name);
    }

    /** The same forge with no cache in between, for audits and anything that must see a push made a moment ago. */
    public function fresh(string $name): ForgejoClient
    {
        $this->get($name);

        return $this->fresh->get($name);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->clients->getProvidedServices());
    }

    /**
     * Who each connection's token belongs to. One unreachable or rejected forge does not hide the rest.
     *
     * @return \Generator<string, array{baseUri: string, token: bool, status: string, login: ?string, admin: ?bool, error: ?string}>
     */
    public function statuses(): \Generator
    {
        foreach ($this->names() as $name) {
            $client = $this->fresh($name);
            $row = ['baseUri' => $client->baseUri(), 'token' => $client->hasToken(), 'status' => 'ok', 'login' => null, 'admin' => null, 'error' => null];
            try {
                $user = $client->currentUser();
                $row['login'] = $user->login;
                $row['admin'] = $user->isAdmin;
            } catch (AuthenticationException $e) {
                $row = ['status' => 'unauthorized', 'error' => 'http_'.$e->status] + $row;
            } catch (ClientExceptionInterface $e) {
                $row = ['status' => 'unreachable', 'error' => $e::class] + $row;
            } catch (ForgejoException $e) {
                $row = ['status' => 'error', 'error' => $e->getMessage()] + $row;
            }
            yield $name => $row;
        }
    }

    public function getIterator(): \Traversable
    {
        foreach ($this->names() as $name) {
            yield $name => $this->get($name);
        }
    }
}
