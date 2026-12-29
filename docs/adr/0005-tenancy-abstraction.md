# ADR-0005: Tenancy is an abstraction, not a bundled package

- **Status:** accepted
- **Date:** 2026-08-05

## Context
Laravel applications use several mutually incompatible tenancy approaches (single DB with a column,
multi-database, multi-schema, or none). The reference agent products avoid the problem entirely by
declaring multi-tenancy out of scope — which is exactly the constraint Pandora exists to remove.

## Decision
Define `TenantResolver` and `ActorResolver` contracts. Every data-bearing table carries a nullable
`tenant_id` string with a global scope. Bundle no tenancy package. Default to a null tenant so
single-tenant applications need zero configuration and every scope is a no-op.

## Alternatives considered
- Depend on a specific tenancy package. Rejected: forces a large dependency and excludes everyone
  using a different one.
- No tenancy at all. Rejected: it is the core differentiator.
- Multi-database tenancy only. Rejected: excludes the most common single-database pattern.

## Consequences
- Works in single-tenant apps with no setup, and in any tenancy scheme with two small bindings.
- Queued jobs must carry tenant context explicitly — the request it was resolved from is long gone.
- Isolation must be proven by tests, not assumed. `tests/Security/` is not optional.

## Amendment — 2026-12-05 (v1 readiness): what shipped

The decision stands, with two precisions.

- **Not every table is tenant-scoped.** `pandora_models` (the model catalog) and
  `pandora_provider_health` carry no `tenant_id`: they describe the deployment's providers, which
  every tenant shares. A tenant narrows which models it may *use* through
  `pandora.models.tenant_restrictions`, applied before routing (ADR-0006), not by owning catalog
  rows. `pandora:flush --tenant` skips both tables for that reason. Every other Pandora table has a
  nullable `tenant_id`, and the tenant-owned models use `BelongsToTenant`.
- **A null tenant is permissive by default, and strict tenancy is opt-in.** "Default to a null
  tenant … every scope is a no-op" is the default and is right for single-tenant applications. In
  a multi-tenant host it means a code path that lost its tenant sees every tenant's rows. Since
  v0.2.2, `pandora.tenancy.strict` (`PANDORA_TENANCY_STRICT`) makes a missing tenant fail closed:
  a null tenant sees only global rows, and creating a tenant-owned row without one throws
  `MissingTenantContext` unless it runs inside `TenantManager::global()`. It is off by default so
  single-tenant installs keep needing no configuration; multi-tenant hosts should turn it on.
