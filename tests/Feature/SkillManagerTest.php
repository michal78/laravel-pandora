<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Pandora\Audit\AuditLog;
use Pandora\Core\Actor\ActorContext;
use Pandora\Core\Actor\ActorManager;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Exceptions\SkillChangeRefused;
use Pandora\Skills\Skill;
use Pandora\Skills\SkillManager;
use Pandora\Tests\Fixtures\AgentFactory;
use Pandora\Tests\Fixtures\TestUser;

function asSkillAuthor(Closure $callback, bool $allowed = true): mixed
{
    /** @var TestUser $user */
    $user = TestUser::query()->firstOrCreate(['email' => 'skill-author@example.test'], ['name' => 'Author', 'password' => 'secret']);
    Gate::define('pandora.agents.manage', static fn (): bool => $allowed);
    Gate::define('pandora.prompts.view', static fn (): bool => $allowed);

    return app(ActorManager::class)->with(ActorContext::forUser($user), $callback);
}

it('creates a local skill, adds a locale variant, and audits both', function (): void {
    $manager = app(SkillManager::class);
    $skill = asSkillAuthor(fn () => $manager->create('Tone of voice', 'Write warmly.', ['description' => 'House style']));
    $variant = asSkillAuthor(fn () => $manager->putVariant($skill, 'da', 'Skriv varmt.'));

    expect($skill->slug)->toBe('tone-of-voice')->and($skill->locale)->toBeNull()
        ->and($variant->slug)->toBe('tone-of-voice')->and($variant->locale)->toBe('da')
        ->and(AuditLog::query()->whereIn('action', ['skill.created', 'skill.variant.created'])->count())->toBe(2);

    asSkillAuthor(fn () => $manager->putVariant($skill, 'da', 'Skriv venligt.'));
    expect(Skill::query()->where('locale', 'da')->sole()->instructions)->toBe('Skriv venligt.');
});

it('disables and deletes a skill together with its variants, detaching it', function (): void {
    $manager = app(SkillManager::class);
    $skill = asSkillAuthor(fn () => $manager->create('Tone', 'Write warmly.'));
    asSkillAuthor(fn () => $manager->putVariant($skill, 'da', 'Skriv varmt.'));
    $agent = AgentFactory::database(['slug' => 'writer']);
    asSkillAuthor(fn () => $manager->attach($agent, $skill));

    asSkillAuthor(fn () => $manager->update($skill, ['enabled' => false]));
    expect(Skill::query()->where('enabled', true)->count())->toBe(0);

    asSkillAuthor(fn () => $manager->delete($skill));
    expect(Skill::query()->count())->toBe(0)
        ->and($agent->skills()->count())->toBe(0);
});

it('refuses bad input', function (): void {
    $manager = app(SkillManager::class);
    $skill = asSkillAuthor(fn () => $manager->create('Tone', 'x'));
    $variant = asSkillAuthor(fn () => $manager->putVariant($skill, 'da', 'y'));

    expect(fn () => asSkillAuthor(fn () => $manager->create('!!!', 'x')))->toThrow(SkillChangeRefused::class)
        ->and(fn () => asSkillAuthor(fn () => $manager->putVariant($skill, 'not a locale', 'x')))->toThrow(SkillChangeRefused::class)
        ->and(fn () => asSkillAuthor(fn () => $manager->putVariant($variant, 'en', 'x')))->toThrow(SkillChangeRefused::class)
        ->and(fn () => asSkillAuthor(fn () => $manager->update($skill, ['slug' => 'other'])))->toThrow(SkillChangeRefused::class);
});

it('authorizes the current actor', function (): void {
    $manager = app(SkillManager::class);

    expect(fn () => $manager->create('No actor', 'x'))->toThrow(AuthorizationDenied::class)
        ->and(fn () => asSkillAuthor(fn () => $manager->create('Denied', 'x'), allowed: false))->toThrow(AuthorizationDenied::class)
        ->and($manager->create('Provisioned', 'x', authorize: false)->slug)->toBe('provisioned');
});

it('removes a locale variant so the default takes over', function (): void {
    $manager = app(SkillManager::class);
    $skill = asSkillAuthor(fn () => $manager->create('Tone', 'Write warmly.'));
    asSkillAuthor(fn () => $manager->putVariant($skill, 'da', 'Skriv varmt.'));

    asSkillAuthor(fn () => $manager->removeVariant($skill, 'da'));
    asSkillAuthor(fn () => $manager->removeVariant($skill, 'da'));

    expect(Skill::query()->pluck('locale')->all())->toBe([null])
        ->and(AuditLog::query()->where('action', 'skill.variant.deleted')->count())->toBe(1);
});
