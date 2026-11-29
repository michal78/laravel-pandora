<?php

declare(strict_types=1);

namespace Pandora\Skills;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pandora\Agents\Agent;
use Pandora\Audit\AuditLogger;
use Pandora\Core\Actor\ActorManager;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Exceptions\SkillChangeRefused;
use Pandora\Runs\Run;
use Pandora\UI\PandoraGate;

/**
 * The public way to author skills, their per-locale variants, and which
 * agents use them.
 *
 * Skills are prompt content, so every write needs agents.manage and
 * prompts.view for the current actor (unless `authorize: false`). Every write
 * is audited. A skill's variants share its slug and version and differ by
 * locale; the default variant has no locale. Writes act in the current tenant.
 */
final class SkillManager
{
    public const EDITABLE = ['name', 'description', 'instructions', 'enabled', 'trigger_hints', 'metadata'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ActorManager $actors,
    ) {}

    /**
     * A new local skill (default variant), enabled unless said otherwise.
     *
     * @param array<string, mixed> $attributes any of EDITABLE
     */
    public function create(string $name, string $instructions, array $attributes = [], bool $authorize = true): Skill
    {
        $this->assertEditable($attributes);
        $this->authorize($authorize);

        $slug = $this->uniqueSlug(Str::slug($name)) ?? throw SkillChangeRefused::unusableName();

        /** @var Skill $skill */
        $skill = Skill::query()->create(array_merge(['enabled' => true], $attributes, [
            'name' => trim($name),
            'slug' => $slug,
            'version' => '1.0.0',
            'locale' => null,
            'instructions' => $instructions,
            'source' => 'local',
            'validation_status' => 'valid',
        ]));

        $this->record('skill.created', $skill);

        return $skill;
    }

    /**
     * Create or replace the $locale variant of a skill.
     */
    public function putVariant(Skill $default, string $locale, string $instructions, ?string $name = null, bool $authorize = true): Skill
    {
        $this->authorize($authorize);

        $locale = Run::normaliseLocale($locale) ?? throw SkillChangeRefused::invalidLocale($locale);

        if ($default->locale !== null) {
            throw SkillChangeRefused::notDefault();
        }

        /** @var Skill|null $variant */
        $variant = Skill::query()
            ->where('slug', $default->slug)
            ->where('version', $default->version)
            ->where('locale', $locale)
            ->first();

        $attributes = [
            'name' => $name ?? $default->name,
            'description' => $default->description,
            'instructions' => $instructions,
            'enabled' => $default->enabled,
        ];

        if ($variant === null) {
            /** @var Skill $variant */
            $variant = Skill::query()->create($attributes + [
                'slug' => $default->slug,
                'version' => $default->version,
                'locale' => $locale,
                'source' => $default->source,
                'validation_status' => $default->validation_status,
            ]);
            $this->record('skill.variant.created', $variant);
        } else {
            $variant->fill($attributes)->save();
            $this->record('skill.variant.updated', $variant);
        }

        return $variant;
    }

    /**
     * Remove the $locale variant of a skill, if there is one. The default
     * variant takes over for that language.
     */
    public function removeVariant(Skill $default, string $locale, bool $authorize = true): void
    {
        $this->authorize($authorize);

        $locale = Run::normaliseLocale($locale) ?? throw SkillChangeRefused::invalidLocale($locale);

        /** @var Skill|null $variant */
        $variant = Skill::query()
            ->where('slug', $default->slug)
            ->where('version', $default->version)
            ->where('locale', $locale)
            ->first();

        if ($variant === null) {
            return;
        }

        $variant->agents()->detach();
        $variant->delete();
        $this->record('skill.variant.deleted', $variant, severity: 'warning');
    }

    /**
     * @param array<string, mixed> $changes any of EDITABLE
     */
    public function update(Skill $skill, array $changes, bool $authorize = true): Skill
    {
        $this->assertEditable($changes);
        $this->authorize($authorize);

        $changed = array_keys(array_filter(
            $changes,
            static fn (mixed $value, string $key): bool => $skill->getAttribute($key) !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($changed === []) {
            return $skill;
        }

        DB::transaction(function () use ($skill, $changes): void {
            $skill->fill($changes)->save();

            // Enabling or disabling a skill applies to all of its variants.
            if (array_key_exists('enabled', $changes) && $skill->locale === null) {
                Skill::query()->where('slug', $skill->slug)->where('version', $skill->version)
                    ->whereNotNull('locale')->update(['enabled' => (bool) $changes['enabled']]);
            }
        });

        $this->record('skill.updated', $skill, ['changed' => $changed]);

        return $skill;
    }

    /**
     * Delete a skill with all its variants, detaching it from every agent.
     */
    public function delete(Skill $skill, bool $authorize = true): void
    {
        $this->authorize($authorize);

        DB::transaction(function () use ($skill): void {
            $family = Skill::query()->where('slug', $skill->slug)->where('version', $skill->version)->get();

            foreach ($family as $member) {
                $member->agents()->detach();
                $member->delete();
            }
        });

        $this->record('skill.deleted', $skill, severity: 'warning');
    }

    public function attach(Agent $agent, Skill $skill, bool $authorize = true): void
    {
        $this->authorize($authorize);

        $agent->attachSkill($skill);
        $this->record('skill.attached', $skill, ['agent_id' => $agent->getKey()]);
    }

    public function detach(Agent $agent, Skill $skill, bool $authorize = true): void
    {
        $this->authorize($authorize);

        $agent->skills()->detach($skill->getKey());
        $this->record('skill.detached', $skill, ['agent_id' => $agent->getKey()]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function assertEditable(array $attributes): void
    {
        $unknown = array_values(array_diff(array_keys($attributes), self::EDITABLE));

        if ($unknown !== []) {
            throw SkillChangeRefused::notEditable($unknown);
        }
    }

    private function authorize(bool $authorize): void
    {
        if (! $authorize) {
            return;
        }

        $user = $this->actors->current()?->authorizable;

        foreach (['agents.manage', 'prompts.view'] as $ability) {
            if ($user === null || ! PandoraGate::forUser($user, $ability)) {
                throw AuthorizationDenied::forAbility(PandoraGate::ability($ability));
            }
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function record(string $action, Skill $skill, array $metadata = [], string $severity = 'info'): void
    {
        $this->audit->record(
            action: $action,
            targetType: 'skill',
            targetId: (string) $skill->getKey(),
            severity: $severity,
            metadata: array_merge(['slug' => $skill->slug, 'version' => $skill->version, 'locale' => $skill->locale], $metadata),
        );
    }

    private function uniqueSlug(string $base): ?string
    {
        if ($base === '') {
            return null;
        }

        $slug = $base;

        for ($suffix = 2; $suffix < 100; $suffix++) {
            if (! Skill::query()->where('slug', $slug)->exists()) {
                return $slug;
            }

            $slug = $base.'-'.$suffix;
        }

        return null;
    }
}
