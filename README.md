# survos/forgejo-bundle

Symfony integration for [survos/forgejo-php](https://github.com/survos/forgejo-php): one client per configured forge,
built from environment variables, with cached reads and a status command.

```bash
composer require survos/forgejo-bundle
```

```yaml
# config/packages/survos_forgejo.yaml
survos_forgejo:
    default_connection: local
    connections:
        local:
            base_uri: '%env(FORGE_URL)%'
            token: '%env(default::FORGE_TOKEN)%'
        hosted:
            base_uri: '%env(FORGE_PUBLIC_URL)%'
            token: '%env(default::FORGE_PUBLIC_TOKEN)%'
            cache_ttl: 0
```

Each connection takes these options:

| Option | Default | |
| --- | --- | --- |
| `base_uri` | required | The forge root. The client adds `/api/v1`. |
| `token` | `null` | Access token. Keep it in an env var. It is sent only to its own forge, and cache keys use a hash of it. |
| `cache_ttl` | `60` | Seconds to keep successful GETs in `cache.app`. `0` turns caching off. |
| `timeout` | `20` | Seconds per request. Redirects are not followed. |
| `page_size` | `50` | Items per page (Forgejo's maximum is 50 by default). |

## Using it

```php
use Survos\Forgejo\ForgejoClient;
use Survos\ForgejoBundle\ConnectionRegistry;

public function __construct(
    private ForgejoClient $forgejo,          // the default connection
    private ForgejoClient $hostedForgejo,    // a named one: <name>Forgejo
    private ConnectionRegistry $forges,      // all of them
) {}

$this->forges->get('local')->repositories('bard');
$this->forges->fresh('hosted')->branch('bard', 'twins', 'main');   // no cache in between
```

## Caching

Successful GETs are cached per connection and per token. Any successful write through the same connection (create,
edit, protect, hook) drops every cached read for that connection. The LFS batch query is a read and changes
nothing. A `git push` or the web UI can change the forge without going through this client, so such changes appear
once the TTL runs out. Use `ConnectionRegistry::fresh()` for audits and for anything that must see a push made a
moment ago.

## Status

```bash
bin/console forgejo:status
```

The command prints each connection's URL, whether a token is set, and the account and admin flag the token belongs
to. It never prints the token. It exits 1 if a forge is unreachable or rejects its token.
