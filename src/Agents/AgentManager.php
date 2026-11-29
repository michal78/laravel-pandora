<?php

declare(strict_types=1);

namespace Pandora\Agents;

use Illuminate\Support\Str;
use Pandora\Audit\AuditLogger;
use Pandora\Core\Actor\ActorManager;
use Pandora\Exceptions\AgentChangeRefused;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Runs\Enums\AutonomyLevel;
use Pandora\UI\PandoraGate;

/**
 * The public way to create, change and delete database-defined agents.
 *
 * It owns the rules the control center used to apply inline: a new agent
 * starts disabled and observe-only, slugs are unique per tenant (including
 * soft-deleted agents), fields owned by a definition class are refused rather
 * than silently reverted later, every change is audited with before/after,
 * and the registry is flushed so the next run sees the change.
 *
 * Tenancy comes from BelongsToTenant on the model: everything here acts in the
 * current tenant. Authorization is against the current actor (agents.manage,
 * plus prompts.view to touch instructions) unless the caller passes
 * `authorize: false`, as for a provisioning command that has authorized
 * itself.
 */
final class AgentManager
{
    /**
     * Attributes a host may set. Excludes the tenant, the slug (derived from
     * the name at creation, then stable) and the definition class.
     */
    public const EDITABLE = [
        'name', 'description', 'avatar_path', 'enabled',
        'system_instructions', 'role_instructions',
        'default_provider', 'default_model', 'fallback_models', 'provider_options',
        'max_iterations', 'max_tool_calls', 'max_duration_seconds', 'context_budget_tokens',
        'token_budget', 'cost_budget_minor', 'currency',
        'autonomy_level', 'memory_policy', 'tool_policy', 'approval_policy', 'delegation_policy',
        'metadata',
    ];

    private const INSTRUCTION_KEYS = ['system_instructions', 'role_instructions'];

    public function __construct(
        private readonly AgentRegistry $registry,
        private readonly AuditLogger $audit,
        private readonly ActorManager $actors,
    ) {}

    /**
     * @param array<string, mixed> $attributes any of EDITABLE; overrides the
     *                                         disabled, observe-only defaults
     */
    public function create(string $name, array $attributes = [], bool $authorize = true): Agent
    {
        $this->assertEditable($attributes);

        if ($authorize) {
            $this->authorize('agents.manage');

            if (array_intersect(array_keys($attributes), self::INSTRUCTION_KEYS) !== []) {
                $this->authorize('prompts.view');
            }
        }

        $slug = $this->uniqueSlug(Str::slug($name)) ?? throw AgentChangeRefused::unusableName();

        /** @var Agent $agent */
        $agent = Agent::query()->create(array_merge([
            'enabled' => false,
            'autonomy_level' => AutonomyLevel::ObserveOnly->value,
        ], $attributes, [
            'name' => trim($name),
            'slug' => $slug,
        ]));

        $this->audit->record(
            action: 'agent.created',
            targetType: 'agent',
            targetId: $agent->id,
            metadata: ['slug' => $agent->slug, 'name' => $agent->name],
        );

        $this->registry->flush();

        return $agent;
    }

    /**
     * Apply $changes. Values equal to what is stored are ignored, so a form
     * that submits every field does not look like a change to everything.
     *
     * @param array<string, mixed> $changes any of EDITABLE
     * @param array<string, mixed> $auditContext extra metadata for the audit entry
     */
    public function update(Agent $agent, array $changes, array $auditContext = [], bool $authorize = true): Agent
    {
        $this->assertEditable($changes);

        if ($authorize) {
            $this->authorize('agents.manage');

            if (array_intersect(array_keys($changes), self::INSTRUCTION_KEYS) !== []) {
                $this->authorize('prompts.view');
            }
        }

        $changes = array_filter(
            $changes,
            static fn (mixed $value, string $key): bool => ! self::sameValue($agent, $key, $value),
            ARRAY_FILTER_USE_BOTH,
        );

        $refused = array_values(array_intersect(array_keys($changes), $this->registry->managedKeysFor($agent)));

        if ($refused !== []) {
            throw AgentChangeRefused::managedByDefinition($refused, (string) $agent->definition_class);
        }

        if ($changes === []) {
            return $agent;
        }

        $before = [];

        foreach (array_keys($changes) as $key) {
            $before[$key] = self::stored($agent, $key);
        }

        $agent->fill($changes)->save();
        $this->registry->flush();

        $this->audit->record(
            action: 'agent.updated',
            targetType: 'agent',
            targetId: $agent->id,
            metadata: array_merge($auditContext, [
                'slug' => $agent->slug,
                'changed' => array_keys($changes),
                'before' => $before,
                'after' => $changes,
            ]),
        );

        return $agent;
    }

    /**
     * Soft-delete a database-defined agent. A class-defined one is refused:
     * the next registry sync would recreate it.
     */
    public function delete(Agent $agent, bool $authorize = true): void
    {
        if ($authorize) {
            $this->authorize('agents.manage');
        }

        if ($this->registry->definitionIsInstalled($agent)) {
            throw AgentChangeRefused::definitionInstalled((string) $agent->definition_class);
        }

        $this->audit->record(
            action: 'agent.deleted',
            targetType: 'agent',
            targetId: $agent->id,
            severity: 'warning',
            metadata: ['slug' => $agent->slug, 'name' => $agent->name],
        );

        $agent->delete();
        $this->registry->flush();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function assertEditable(array $attributes): void
    {
        $unknown = array_values(array_diff(array_keys($attributes), self::EDITABLE));

        if ($unknown !== []) {
            throw AgentChangeRefused::notEditable($unknown);
        }
    }

    private function authorize(string $ability): void
    {
        $user = $this->actors->current()?->authorizable;

        if ($user === null || ! PandoraGate::forUser($user, $ability)) {
            throw AuthorizationDenied::forAbility(PandoraGate::ability($ability));
        }
    }

    private static function stored(Agent $agent, string $key): mixed
    {
        $value = $agent->getAttribute($key);

        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    private static function sameValue(Agent $agent, string $key, mixed $value): bool
    {
        $stored = self::stored($agent, $key);
        $value = $value instanceof \BackedEnum ? $value->value : $value;

        // Numeric strings from forms against integer columns, and the like.
        if (is_scalar($stored) && is_scalar($value)) {
            return (string) $stored === (string) $value;
        }

        return $stored === $value;
    }

    /**
     * A slug nobody in this tenant uses, soft-deleted agents included, so a
     * deleted agent's slug is never silently reused. Suffixed if taken.
     */
    private function uniqueSlug(string $base): ?string
    {
        if ($base === '') {
            return null;
        }

        $slug = $base;

        for ($suffix = 2; $suffix < 100; $suffix++) {
            if (! Agent::query()->withTrashed()->where('slug', $slug)->exists()) {
                return $slug;
            }

            $slug = $base.'-'.$suffix;
        }

        return null;
    }
}
