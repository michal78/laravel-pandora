<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Pandora\Agents\AgentRunner;
use Pandora\Approvals\Approval;
use Pandora\Approvals\ApprovalManager;
use Pandora\Approvals\Enums\ApprovalKind;
use Pandora\Approvals\Enums\ApprovalScope;
use Pandora\Approvals\Enums\ApprovalStatus;
use Pandora\Core\Actor\ActorContext;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Providers\Data\ToolCall;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Tests\Fixtures\TestUser;
use Pandora\Tests\Fixtures\Tools\RefundOrderTool;
use Pandora\Tests\Support\MakesTools;
use Pandora\UI\Livewire\ApprovalsIndex;
use Pandora\UI\Livewire\Chat;

/**
 * A confirmation is answered by the person who asked -- from the page they are
 * on, without `approvals.resolve`.
 *
 * ApprovalManager has let the requester of a `confirmation` resolve it since
 * Phase 2, but the chat card and the Approvals page only drew buttons for
 * `approvals.resolve` holders. A run that paused to ask its own user "did you
 * mean that?" therefore waited for an administrator, or for expiry.
 *
 * The pages now draw from the manager's own rule, and every action still goes
 * back through the manager: a non-requester without the ability is refused
 * whatever the browser sends, the requester cannot approve an `approval`, and
 * the requester cannot widen their own confirmation into a standing decision
 * that would cover a later `approval`-kind pause.
 */
uses(MakesTools::class);

/**
 * A chat run by the tool user, in a conversation they own.
 */
function confirmationChatRun(object $test): Run
{
    $user = $test->toolUser();

    $test->conversation = $test->makeConversation($test->agent(), [
        'created_by_type' => $user::class,
        'created_by_id' => (string) $user->getKey(),
    ]);

    return app(AgentRunner::class)
        ->agent($test->agent())
        ->forUser($user)
        ->inConversation($test->conversation)
        ->run('Refund ORD-1234.');
}

beforeEach(function (): void {
    RefundOrderTool::$refunds = [];
    $this->registerTools([RefundOrderTool::class]);
    $this->agentAllows(['refund_order']);

    // Nobody in this file holds the ability. Everything that works here works
    // because the actor is the requester, and for no other reason.
    Gate::define('pandora.approvals.resolve', static fn (): bool => false);

    $this->fakeProvider()
        ->willRequestTools([new ToolCall('call_1', 'refund_order', [
            'reference' => 'ORD-1234', 'amount_minor' => 4200,
        ])])
        ->willRespondWith('Refunded.');

    $this->stranger = TestUser::create([
        'name' => 'Stranger', 'email' => 'stranger@example.test', 'password' => 'secret',
    ]);
});

/**
 * The run paused for its own user's confirmation.
 */
function pausedForConfirmation(object $test): Approval
{
    $test->agentApprovalPolicy(['require_confirmation' => ['refund_order']]);

    $run = confirmationChatRun($test);

    /** @var Approval $approval */
    $approval = Approval::query()->where('run_id', $run->getKey())->firstOrFail();

    expect($approval->kind)->toBe(ApprovalKind::Confirmation)
        ->and($approval->requested_by_id)->toBe((string) $test->toolUser()->getKey());

    return $approval;
}

it('offers the requester confirm and decline on their own confirmation in the chat card', function (): void {
    pausedForConfirmation($this);

    $this->actingAs($this->toolUser());

    Livewire::test(Chat::class, ['conversation' => (string) $this->conversation->getKey()])
        ->assertSee('Confirm')
        ->assertSee('Decline')
        ->assertDontSee('Waiting for someone who can approve this');
});

it('lets the requester confirm their own confirmation from the chat card, and the run finishes', function (): void {
    $approval = pausedForConfirmation($this);

    $this->actingAs($this->toolUser());

    Livewire::test(Chat::class, ['conversation' => (string) $this->conversation->getKey()])
        ->call('approve', (string) $approval->getKey())
        ->assertSet('approvalError', null);

    /** @var Approval $resolved */
    $resolved = Approval::query()->findOrFail($approval->getKey());

    expect($resolved->status)->toBe(ApprovalStatus::Approved)
        ->and($resolved->scope)->toBe(ApprovalScope::Once)
        ->and($resolved->resolved_by_id)->toBe((string) $this->toolUser()->getKey())
        ->and(RefundOrderTool::$refunds)->toHaveCount(1)
        ->and(Run::query()->findOrFail($approval->run_id)->state)->toBe(RunState::Completed);
});

it('lets the requester decline their own confirmation from the chat card', function (): void {
    $approval = pausedForConfirmation($this);

    $this->actingAs($this->toolUser());

    Livewire::test(Chat::class, ['conversation' => (string) $this->conversation->getKey()])
        ->call('denyApproval', (string) $approval->getKey())
        ->assertSet('approvalError', null);

    expect(Approval::query()->findOrFail($approval->getKey())->status)->toBe(ApprovalStatus::Denied)
        ->and(RefundOrderTool::$refunds)->toBe([]);
});

it('refuses another user without the ability, from either page, whatever the browser sends', function (): void {
    $approval = pausedForConfirmation($this);

    $this->actingAs($this->stranger);

    // The action called directly -- no button is needed to send it.
    Livewire::test(Chat::class)
        ->call('approve', (string) $approval->getKey())
        ->assertSet('approvalError', 'You are not authorized to perform this action.');

    Livewire::test(ApprovalsIndex::class)
        ->assertSee('Not yours to decide')
        ->assertDontSee('Review')
        ->call('approve', (string) $approval->getKey(), 'once')
        ->assertSet('error', 'You are not authorized to perform this action.')
        ->call('deny', (string) $approval->getKey())
        ->assertSet('error', 'You are not authorized to perform this action.');

    expect(Approval::query()->findOrFail($approval->getKey())->status)->toBe(ApprovalStatus::Pending)
        ->and(RefundOrderTool::$refunds)->toBe([]);
});

it('refuses the requester an approval-kind item, and offers them no buttons for it', function (): void {
    // No confirmation policy: a high-risk refund pauses for APPROVAL, which is
    // somebody else's decision even though this user asked for it.
    $run = confirmationChatRun($this);

    /** @var Approval $approval */
    $approval = Approval::query()->where('run_id', $run->getKey())->firstOrFail();

    expect($approval->kind)->toBe(ApprovalKind::Approval)
        ->and($approval->requested_by_id)->toBe((string) $this->toolUser()->getKey());

    $this->actingAs($this->toolUser());

    Livewire::test(Chat::class, ['conversation' => (string) $this->conversation->getKey()])
        ->assertSee('Waiting for someone who can approve this')
        ->assertDontSee('Decline')
        ->call('approve', (string) $approval->getKey())
        ->assertSet('approvalError', 'You are not authorized to perform this action.');

    Livewire::test(ApprovalsIndex::class)
        ->assertSee('Not yours to decide')
        ->call('approve', (string) $approval->getKey(), 'once')
        ->assertSet('error', 'You are not authorized to perform this action.');

    expect(Approval::query()->findOrFail($approval->getKey())->status)->toBe(ApprovalStatus::Pending)
        ->and(RefundOrderTool::$refunds)->toBe([]);
});

it('lets the requester confirm once from the Approvals page, offering nothing wider', function (): void {
    $approval = pausedForConfirmation($this);

    $this->actingAs($this->toolUser());

    Livewire::test(ApprovalsIndex::class)
        ->assertSee('Review')
        ->call('select', (string) $approval->getKey())
        ->assertSee('Confirm')
        ->assertDontSee('Approve for this run')
        ->assertDontSee('Approve and remember')
        ->call('approve', (string) $approval->getKey(), 'once')
        ->assertSet('error', null);

    expect(Approval::query()->findOrFail($approval->getKey())->status)->toBe(ApprovalStatus::Approved)
        ->and(RefundOrderTool::$refunds)->toHaveCount(1);
});

it('refuses the requester a confirmation scope that outlives the call', function (string $scope): void {
    // `coveringApproval()` matches a run or remembered decision on tool and
    // requester, not on kind -- so a self-confirmation "for this run" would
    // have pre-approved the next approval-kind pause for the same tool.
    $approval = pausedForConfirmation($this);

    $this->actingAs($this->toolUser());

    Livewire::test(ApprovalsIndex::class)
        ->call('approve', (string) $approval->getKey(), $scope)
        ->assertSet('error', 'You are not authorized to perform this action.');

    expect(fn () => app(ApprovalManager::class)->approve(
        $approval->fresh(),
        ActorContext::forUser($this->toolUser()),
        ApprovalScope::from($scope),
    ))->toThrow(AuthorizationDenied::class);

    expect(Approval::query()->findOrFail($approval->getKey())->status)->toBe(ApprovalStatus::Pending)
        ->and(RefundOrderTool::$refunds)->toBe([]);
})->with(['run', 'remembered']);

it('shows which fields a policy changed, but not their values, to a requester without tools.io.view', function (): void {
    // The before and after of a policy rewrite are tool arguments, so tool
    // I/O: both pages already hid the arguments themselves behind
    // `tools.io.view`, and drew the diff of them in full regardless.
    $approval = pausedForConfirmation($this);
    $approval->forceFill(['proposed_modifications' => [
        ['field' => 'amount_minor', 'from' => 'DIFF-FROM-SENTINEL', 'to' => 'DIFF-TO-SENTINEL'],
    ]])->save();

    $this->actingAs($this->toolUser());

    Livewire::test(Chat::class, ['conversation' => (string) $this->conversation->getKey()])
        ->assertSee('amount_minor')
        ->assertDontSee('DIFF-FROM-SENTINEL')
        ->assertDontSee('DIFF-TO-SENTINEL');

    Livewire::test(ApprovalsIndex::class)
        ->call('select', (string) $approval->getKey())
        ->assertSee('amount_minor')
        ->assertDontSee('DIFF-FROM-SENTINEL')
        ->assertDontSee('DIFF-TO-SENTINEL');

    Gate::define('pandora.tools.io.view', static fn (): bool => true);

    Livewire::test(Chat::class, ['conversation' => (string) $this->conversation->getKey()])
        ->assertSee('DIFF-FROM-SENTINEL')
        ->assertSee('DIFF-TO-SENTINEL');

    Livewire::test(ApprovalsIndex::class)
        ->call('select', (string) $approval->getKey())
        ->assertSee('DIFF-FROM-SENTINEL')
        ->assertSee('DIFF-TO-SENTINEL');
});
