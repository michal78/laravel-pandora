# Tenancy

Pandora bundles no tenancy package and assumes nothing about yours. Every
Pandora table carries a nullable `tenant_id`, and almost every model scopes
itself to the current tenant. A single-tenant application changes nothing: the
default resolver returns no tenant, and every tenant scope is then a no-op.

Read ADR-0005 for the reasoning.

## Telling Pandora who the tenant is

Implement `Pandora\Contracts\TenantResolver` and name it in config:

```php
use Pandora\Contracts\TenantResolver;
use Pandora\Core\Tenancy\TenantContext;

final class TeamTenantResolver implements TenantResolver
{
    public function current(): ?TenantContext
    {
        $team = auth()->user()?->currentTeam;

        return $team === null ? null : new TenantContext((string) $team->getKey(), $team->name);
    }

    public function with(?TenantContext $tenant, \Closure $callback): mixed
    {
        return $callback();
    }
}
```

```php
// config/pandora.php
'tenancy' => [
    'enabled' => env('PANDORA_TENANCY_ENABLED', false),
    'strict' => env('PANDORA_TENANCY_STRICT', false),
    'resolver' => App\Pandora\TeamTenantResolver::class,
],
```

`TenantContext` is a value object, an id string and an optional name. Pandora
never assumes your tenant table exists, what its key type is, or that it is in
the same database.

The resolver is wrapped by `TenantManager`, which is what the rest of Pandora
asks. `TenantManager::with($tenant, fn () => ...)` overrides the current tenant
for the length of a callback. Queued jobs carry their tenant id and re-enter it
that way, because the request that resolved it is gone by the time a worker
runs the job. `TenantManager` does not call your resolver's `with()`. It keeps
its own override, so your `with()` can be a pass-through.

A resolver must be safe to call outside an HTTP request. In a worker it is
asked only when nothing has overridden the tenant.

**`tenancy.enabled` switches nothing on.** Nothing in the package reads it, not
even `pandora:status`. Binding a resolver that returns a tenant is what turns
tenancy on.

## What the scope does

Models that use `Pandora\Core\Tenancy\Concerns\BelongsToTenant` get two
behaviours:

- **A global scope.** With a tenant resolved, every query, `find()` included,
  is constrained to `tenant_id = <current>`.
- **Stamping.** Creating a row with no `tenant_id` stamps the current tenant.

Two models are deliberately not tenant-scoped, because they describe the
deployment rather than a tenant: the model catalog (`CatalogModel`) and
provider health (`ProviderHealthRecord`).

## Strict mode

With no tenant resolved, the non-strict default disables the scope entirely.
That is right for a single-tenant application and wrong for a multi-tenant one,
where "no tenant" usually means a code path that forgot to set one.

`tenancy.strict` (`PANDORA_TENANCY_STRICT`) makes a missing tenant fail closed:

- Queries with no tenant see **only global rows** (`tenant_id IS NULL`), never
  every tenant's.
- Creating a tenant-scoped row with no tenant throws `MissingTenantContext`.

Multi-tenant hosts should turn it on.

To write a global row deliberately in strict mode, such as installation-wide
memory or a deployment-wide credential, wrap the write:

```php
app(TenantManager::class)->global(function () {
    // rows created here get tenant_id = null without throwing
});
```

`global()` is `with(null, ...)` plus permission to create null-tenant rows.
Outside strict mode it is just a no-tenant context.

## Crossing tenants

`Model::acrossAllTenants()` returns a query with the tenant scope removed. Every
call site is a potential cross-tenant leak, which is why the name is long and
greppable. Pandora's own uses include:

- the automation scheduler, which claims due occurrences for every tenant and
  dispatches each inside its own tenant;
- event-trigger lookup;
- the channel inbox, which finds the account a message is addressed to before
  any tenant is known (below);
- broadcast channel authorization, which loads the row and then compares its
  tenant with the subscriber's;
- the global budget, which sums usage across every tenant on purpose.

## Where tenancy needs the host's help

### Webhooks

The webhook route runs outside the control center's middleware and has no
session. The receiver looks the automation up through the tenant-scoped model.
So:

- **Strict:** with no tenant resolved, only global automations are visible, and
  a tenant's webhook answers 404.
- **Non-strict:** with no tenant resolved, the scope is off. The automation is
  found by its id, and the signature authenticates the sender. But the webhook
  path does not enter the automation's tenant before it creates the run. The
  run, its session and everything recorded under it are stamped with the
  request's tenant, which is none. A tenant's automation then produces global
  rows. (Scheduled and event-triggered occurrences are dispatched inside the
  automation's tenant and are not affected.)

In either mode, resolve the tenant from the request. Either your resolver works
it out, or you add middleware that does it in `automation.webhooks.middleware`,
which is empty by default.

See [automations](automations.md).

### Channels

An inbound channel message carries no trustworthy tenant. The inbox finds the
channel account across all tenants by its provider and external workspace id,
then enters **the account's** tenant and handles the message inside it. The
tenant never comes from the payload. A message for an account nobody
registered is refused and not audited, because there is no tenant to audit it
against. See [channels](channels.md).

### The MCP server

Pandora's own MCP server records the tenant the host resolved for the request,
and a tool call is evaluated against that tenant, `tools.tenants` included.
Resolving the tenant from the bearer token is the host's job, in
`mcp.server.middleware`. See [MCP](mcp.md).

## Per-tenant configuration

| Key | Effect |
|---|---|
| `tools.tenants` | Authorization layer 3. A tenant listed here may use only its `allow` list, minus `deny`. A tenant not listed is unrestricted. |
| `models.tenant_restrictions` | An allowlist of `provider/model` (or `provider/*`) per tenant. It is applied to the routing candidates before routing, so a fallback chain cannot leave it. |
| `budgets.tenant` | Token and cost limits per tenant per budget period. `budgets.global` spans all tenants. |
| Credentials | Resolved per agent, then per tenant, then deployment-wide. See [providers](providers.md). |

## Per-tenant data that is easy to miss

- **Agents.** The agent registry is keyed by tenant. A class definition is
  synced into each tenant the first time an agent is looked up there. A slug
  from another tenant answers 404 on the agent page, the same as one that never
  existed.
- **Delegation** to an agent in another tenant is refused, and the refusal reads
  as if the agent did not exist. See [delegation](delegation.md).
- **MCP servers** may be global (`tenant_id` null) or per tenant. Two global
  servers may not share a namespace or slug.
- **Workspaces** created in the control center are rooted at
  `<base>/<tenant>/<slug>`.
- **`pandora:flush --tenant=<id>`** deletes that tenant's conversations, runs
  and usage. It skips the model catalog and provider health, which have no
  `tenant_id`, and says so.
- **The audit trail** (`AuditTrail::paginate()`) reads only the current tenant.
  The tenant is never a parameter.

## Checking it

```bash
php artisan pandora:status
```

The `Tenancy` line reports the bound resolver and whether `TenantManager`
enforces strict mode: `single-tenant (null resolver)`, `single-tenant, strict
(null resolver: only global rows)`, `multi-tenant (not strict)` or
`multi-tenant, strict`, the last two followed by the resolver's class name. It
does not call the resolver, so it cannot tell you that your resolver returns a
tenant. On a fresh install:

```text
  Tenancy ...................................... single-tenant (null resolver)
```

## Related

- ADR-0005, the tenancy abstraction
- `docs/architecture/security-model.md`, tenant isolation
- [Control-center access](access.md): abilities are per user, not per tenant
