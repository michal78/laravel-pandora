<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Pandora\Agents\Agent;
use Pandora\Context\ContextBuilder;
use Pandora\Context\ContextRequest;
use Pandora\Conversations\Session;
use Pandora\Messages\Enums\MessageRole;
use Pandora\Providers\Data\ChatMessage;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Skills\Skill;
use Pandora\Tests\Fixtures\AgentFactory;

/**
 * @return list<ChatMessage>
 */
function promptFor(Agent $agent, ?string $locale = null): array
{
    /** @var Session $session */
    $session = Session::query()->create([
        'agent_id' => $agent->getKey(), 'channel' => 'web', 'origin' => 'test', 'isolation_key' => (string) Str::ulid(),
    ]);

    /** @var Run $run */
    $run = Run::query()->create([
        'agent_id' => $agent->getKey(),
        'session_id' => $session->getKey(),
        'state' => RunState::Running->value,
        'trigger_type' => 'user_message',
        'correlation_id' => (string) Str::ulid(),
        'metadata' => $locale === null ? null : ['locale' => $locale],
    ]);

    return app(ContextBuilder::class)->build(new ContextRequest($run, $agent->refresh(), $session, 100000))->messages;
}

function skillText(array $messages): string
{
    $match = array_values(array_filter($messages, static fn ($m): bool => str_contains($m->content, '<skills>')));

    return $match === [] ? '' : $match[0]->content;
}

function makeSkill(array $attributes): Skill
{
    /** @var Skill $skill */
    $skill = Skill::query()->create(array_merge([
        'name' => 'Tone', 'slug' => 'tone', 'version' => '1.0.0', 'instructions' => 'Write warmly.', 'enabled' => true,
    ], $attributes));

    return $skill;
}

it('includes an attached, enabled skill in the user role', function (): void {
    $agent = AgentFactory::database(['slug' => 'writer']);
    $agent->attachSkill(makeSkill([]));

    $messages = promptFor($agent);
    $skills = array_values(array_filter($messages, static fn ($m): bool => str_contains($m->content, '<skills>')));

    expect($skills)->toHaveCount(1)
        ->and($skills[0]->role)->toBe(MessageRole::User)
        ->and($skills[0]->content)->toContain('### Tone')->toContain('Write warmly.');
});

it('leaves out disabled skills, disabled attachments, invalid skills and unattached skills', function (): void {
    $agent = AgentFactory::database(['slug' => 'writer']);
    $agent->attachSkill(makeSkill(['slug' => 'off', 'name' => 'Off', 'enabled' => false]));
    $agent->attachSkill(makeSkill(['slug' => 'detached', 'name' => 'Detached']), enabled: false);
    $agent->attachSkill(makeSkill(['slug' => 'broken', 'name' => 'Broken', 'validation_status' => 'invalid']));
    makeSkill(['slug' => 'elsewhere', 'name' => 'Elsewhere']);

    expect(skillText(promptFor($agent)))->toBe('');
});

it('picks the variant for the run\'s locale and falls back to the default', function (): void {
    $agent = AgentFactory::database(['slug' => 'writer']);
    $default = makeSkill(['instructions' => 'Write warmly.']);
    makeSkill(['locale' => 'da', 'name' => 'Tone', 'instructions' => 'Skriv varmt.']);
    $agent->attachSkill($default);

    expect(skillText(promptFor($agent, 'da')))->toContain('Skriv varmt.')->not->toContain('Write warmly.')
        ->and(skillText(promptFor($agent, 'da-DK')))->toContain('Skriv varmt.')
        ->and(skillText(promptFor($agent, 'fr')))->toContain('Write warmly.')
        ->and(skillText(promptFor($agent)))->toContain('Write warmly.');
});

it('caps how many skills and how much text reach the prompt', function (): void {
    config(['pandora.skills.context.max_skills' => 2, 'pandora.skills.context.max_chars_per_skill' => 300]);
    $agent = AgentFactory::database(['slug' => 'writer']);

    foreach (['a', 'b', 'c'] as $slug) {
        $agent->attachSkill(makeSkill(['slug' => $slug, 'name' => strtoupper($slug), 'instructions' => str_repeat('x', 1000)]));
    }

    $text = skillText(promptFor($agent));

    expect(substr_count($text, '### '))->toBe(2)
        ->and(substr_count($text, '[truncated]'))->toBe(2);
});

it('never shows one tenant another tenant\'s variant', function (): void {
    $agent = inTenant('acme', function () {
        $agent = AgentFactory::database(['slug' => 'writer']);
        $agent->attachSkill(makeSkill(['instructions' => 'Acme default.']));

        return $agent;
    });
    inTenant('globex', fn () => makeSkill(['locale' => 'da', 'instructions' => 'Globex secret.']));

    expect(inTenant('acme', fn () => skillText(promptFor($agent, 'da'))))->toContain('Acme default.')->not->toContain('Globex secret.');
});
