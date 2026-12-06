<?php

declare(strict_types=1);

use Pandora\Agents\Agent;
use Pandora\Skills\Skill;
use Pandora\Tests\Fixtures\AgentFactory;
use Pandora\Tests\Fixtures\Tools\LookupOrderTool;
use Pandora\Tests\Fixtures\Tools\RefundOrderTool;
use Pandora\Tools\ToolRegistry;

/**
 * "Which tools does this skill need that the agent cannot call?" has to be
 * answered the way the gatekeeper answers "may the agent call this?".
 *
 * It used to be `array_diff($required, $allow)`: a `group:` grant, an alias or
 * a `name@version` reported a callable tool as missing, and a tool the agent's
 * deny list carves out of its allowlist was reported as available.
 */
beforeEach(function (): void {
    app(ToolRegistry::class)->flush()->registerMany([LookupOrderTool::class, RefundOrderTool::class]);
});

function skillNeeding(array $tools): Skill
{
    /** @var Skill $skill */
    $skill = Skill::query()->create([
        'name' => 'Refunds',
        'slug' => 'refunds-'.substr(uniqid(), -6),
        'instructions' => 'Handle refunds.',
        'required_tools' => $tools,
    ]);

    return $skill;
}

/**
 * @param array{allow?: list<string>, deny?: list<string>} $policy
 */
function agentWithPolicy(array $policy): Agent
{
    return AgentFactory::database(['slug' => 'skilled-'.substr(uniqid(), -6), 'tool_policy' => $policy]);
}

it('counts a group grant as meeting the requirement', function (): void {
    $agent = agentWithPolicy(['allow' => ['group:billing']]);

    expect(skillNeeding(['refund_order'])->unmetToolRequirements($agent))->toBe([]);
});

it('counts an alias or a versioned reference on either side', function (): void {
    $agent = agentWithPolicy(['allow' => ['refund_order@1.0']]);

    expect(skillNeeding(['issue_refund'])->unmetToolRequirements($agent))->toBe([]);
});

it('reports a tool the deny list carves out of the allowlist', function (): void {
    $agent = agentWithPolicy(['allow' => ['refund_order'], 'deny' => ['group:billing']]);

    expect(skillNeeding(['refund_order'])->unmetToolRequirements($agent))->toBe(['refund_order']);
});

it('reports a required tool that is not registered at all', function (): void {
    $agent = agentWithPolicy(['allow' => ['send_notification']]);

    expect(skillNeeding(['send_notification'])->unmetToolRequirements($agent))->toBe(['send_notification']);
});

it('still reports a tool simply not granted', function (): void {
    $agent = agentWithPolicy(['allow' => ['lookup_order']]);

    expect(skillNeeding(['lookup_order', 'refund_order'])->unmetToolRequirements($agent))->toBe(['refund_order']);
});
