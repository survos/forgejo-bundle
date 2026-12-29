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
| `web_uri` | `base_uri` | Where people open the forge in a browser, when that differs from the API address (a local proxy name, say). The navbar and profiler link there. |
| `orgs` | `[]` | Organizations this app works in, such as `[bard]`. Each becomes a shortcut under its forge in the navbar dropdown. No API call is made. |
| `token` | `null` | Access token. Keep it in an env var. It is sent only to its own forge, and cache keys use a hash of it. |
| `cache_ttl` | `60` | Seconds to keep successful GETs in `cache.app`. `0` turns caching off. |
| `timeout` | `20` | Seconds per request. Redirects are not followed. |
| `page_size` | `50` | Items per page (Forgejo's maximum is 50 by default). |

Top-level options: `default_connection` (required with more than one), `admin_role` and `navbar` (see below).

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

## Debug toolbar and admin navbar

In debug mode a **Forgejo** panel joins the Symfony profiler. It lists each connection's URL, whether a token is
set and its cache TTL, then every request: connection, method, URL, status, time and whether it was a cache hit,
a miss, a write or a fresh (uncached) read. Tokens never appear there. The requests also show in Symfony's HTTP
Client panel; this one adds the connection and the cache.

With [survos/tabler-bundle](https://github.com/survos/tabler-bundle), a **Forgejo** dropdown in the admin navbar
links to each forge's web interface, and under each to the organizations its `orgs` option lists. It shows in debug mode, as the admin bar does, and otherwise only to
`admin_role` (default `ROLE_ADMIN`). Set `navbar: false` to leave it out. In the panel, a 404 counts as "not
found" rather than failed: it is how a lookup learns something is absent.

## Status

```bash
bin/console forgejo:status
```

The command prints each connection's URL, whether a token is set, and the account and admin flag the token belongs
to. It never prints the token. It exits 1 if a forge is unreachable or rejects its token.
