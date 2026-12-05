<?php

declare(strict_types=1);

namespace Pandora\Agents;

use Illuminate\Support\Str;
use Pandora\Runs\Enums\AutonomyLevel;

/**
 * The fluent builder an AgentDefinition class configures.
 *
 * A blueprint is a plain value collector -- it touches no database. The
 * registry decides when and how to synchronise it, which keeps definitions
 * trivially unit-testable.
 *
 * Fields left unset are NOT synchronised, so an operator's control-center edit
 * to a field the class does not express is preserved across deploys.
 */
final class AgentBlueprint
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    public function __construct(
        private readonly string $slug,
    ) {}

    public static function for(string $slug): self
    {
        return new self($slug);
    }

    public function name(string $name): self
    {
        $this->attributes['name'] = $name;

        return $this;
    }

    public function description(string $description): self
    {
        $this->attributes['description'] = $description;

        return $this;
    }

    /**
     * The agent's persona and task instructions.
     *
     * This sets `role_instructions`. The framework's own safety boundary lives
     * in `system_instructions` and is not settable here by design.
     */
    public function instructions(string $instructions): self
    {
        $this->attributes['role_instructions'] = trim($instructions);

        return $this;
    }

    public function model(string $provider, string $model): self
    {
        $this->attributes['default_provider'] = $provider;
        $this->attributes['default_model'] = $model;

        return $this;
    }

    /**
     * Ordered failover chain, tried in the order written.
     *
     * Each entry is `provider/model` or `provider:model` (the two are
     * equivalent), or a bare `model` that stays on the agent's own provider.
     * The colon form names a provider only when the part before the first
     * colon is a configured provider key, so a bare Ollama tag such as
     * `llama3:8b` still means that model on the agent's provider.
     *
     * @param list<string> $models
     */
    public function fallback(array $models): self
    {
        $this->attributes['fallback_models'] = $models;

        return $this;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function options(array $options): self
    {
        $this->attributes['provider_options'] = $options;

        return $this;
    }

    /**
     * The tools this agent may request — authorization layer 2.
     *
     * Names, `name@version` references, aliases, or `group:name` for a whole
     * group. An agent with no allowlist can request NO tools: a support agent
     * must be given a shell deliberately, never by omission.
     *
     * @param list<string> $tools
     */
    public function tools(array $tools): self
    {
        $this->attributes['tool_policy'] = [
            'allow' => $tools,
            'deny' => $this->toolPolicy()['deny'] ?? [],
        ];

        return $this;
    }

    /**
     * Tools this agent may never request, whatever the allowlist says. Denial
     * wins, so a group allowlist can be granted with one member carved out.
     *
     * @param list<string> $tools
     */
    public function denyTools(array $tools): self
    {
        $this->attributes['tool_policy'] = [
            'allow' => $this->toolPolicy()['allow'] ?? [],
            'deny' => $tools,
        ];

        return $this;
    }

    /**
     * The agents this agent may delegate to, by slug.
     *
     * Unset means it delegates to nothing, which is the default. Naming an
     * agent here does not hand this agent that agent's tools: the child run's
     * abilities are the INTERSECTION of the two, so this list decides who may
     * be asked, never what the answer is allowed to do.
     *
     * @param list<string> $agents
     */
    public function delegatesTo(array $agents): self
    {
        $this->attributes['delegation_policy'] = ['allow' => $agents];

        return $this;
    }

    /**
     * @return array{allow?: list<string>, deny?: list<string>}
     */
    private function toolPolicy(): array
    {
        /** @var array{allow?: list<string>, deny?: list<string>} $policy */
        $policy = $this->attributes['tool_policy'] ?? [];

        return $policy;
    }

    public function maxIterations(int $iterations): self
    {
        $this->attributes['max_iterations'] = $iterations;

        return $this;
    }

    public function maxToolCalls(int $calls): self
    {
        $this->attributes['max_tool_calls'] = $calls;

        return $this;
    }

    public function timeout(int $seconds): self
    {
        $this->attributes['max_duration_seconds'] = $seconds;

        return $this;
    }

    public function contextBudget(int $tokens): self
    {
        $this->attributes['context_budget_tokens'] = $tokens;

        return $this;
    }

    public function autonomy(AutonomyLevel $level): self
    {
        $this->attributes['autonomy_level'] = $level->value;

        return $this;
    }

    public function enabled(bool $enabled = true): self
    {
        $this->attributes['enabled'] = $enabled;

        return $this;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function metadata(array $metadata): self
    {
        $this->attributes['metadata'] = $metadata;

        return $this;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return $this->attributes + [
            'slug' => $this->slug,
            'name' => Str::headline($this->slug),
        ];
    }

    /**
     * Only the keys the definition explicitly set -- the fields that are
     * authoritative over database edits.
     *
     * @return list<string>
     */
    public function managedKeys(): array
    {
        return array_keys($this->attributes);
    }
}
