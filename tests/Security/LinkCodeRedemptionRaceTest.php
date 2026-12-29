<?php

declare(strict_types=1);

use Pandora\Audit\AuditLog;
use Pandora\Channels\ChannelIdentity;
use Pandora\Channels\ChannelLinkCode;
use Pandora\Channels\LinkCodes;
use Pandora\Exceptions\ChannelLinkDenied;
use Pandora\Tests\Support\MakesChannels;

/**
 * T3 -- a link code is single-use under concurrency, not just in sequence.
 *
 * `redeem()` read the code, checked it was unconsumed, then wrote. Two
 * requests carrying the same code could both pass the check before either
 * wrote, and both "succeed" -- the second silently re-pointing the identity
 * at a different host user. Redemption is now a conditional UPDATE the
 * database lets exactly one request win.
 *
 * SQLite has no concurrent writers, so the race is reproduced by landing the
 * winner's write in the gap: the moment the loser has READ the code row, a
 * competing redemption consumes it.
 */
uses(MakesChannels::class);

beforeEach(function (): void {
    $this->account = $this->makeChannelAccount();
    $this->identity = $this->makeIdentity($this->account, 'U-1');
    $this->codes = app(LinkCodes::class);
});

it('lets only one of two concurrent redemptions of a code succeed', function (): void {
    $winner = $this->actingAsUser();
    $loser = $this->actingAsUser();

    $code = $this->codes->issue($this->identity);

    $raced = false;

    ChannelLinkCode::retrieved(function (ChannelLinkCode $record) use (&$raced, $winner): void {
        if ($raced) {
            return;
        }

        $raced = true;

        // The competing request's consuming write, committed between the
        // loser's read and the loser's write.
        ChannelLinkCode::query()->whereKey($record->getKey())->update([
            'consumed_at' => now(),
            'redeemed_by_type' => $winner::class,
            'redeemed_by_id' => (string) $winner->getKey(),
        ]);
    });

    expect(fn () => $this->codes->redeem($code, $loser))->toThrow(ChannelLinkDenied::class);

    /** @var ChannelIdentity $identity */
    $identity = ChannelIdentity::query()->findOrFail($this->identity->getKey());

    expect($identity->linked_user_id)->not->toBe((string) $loser->getKey())
        ->and(ChannelLinkCode::query()->sole()->redeemed_by_id)->toBe((string) $winner->getKey())
        ->and(AuditLog::query()->where('action', 'channel.identity_linked')->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'channel.link_failed')->count())->toBe(1);
});

it('does not consume the code when the identity was linked underneath it', function (): void {
    $first = $this->actingAsUser();
    $second = $this->actingAsUser();

    $code = $this->codes->issue($this->identity);

    $raced = false;

    ChannelIdentity::retrieved(function (ChannelIdentity $identity) use (&$raced, $first): void {
        if ($raced) {
            return;
        }

        $raced = true;

        ChannelIdentity::query()->whereKey($identity->getKey())->update([
            'linked_user_type' => $first::class,
            'linked_user_id' => (string) $first->getKey(),
            'link_epoch' => $identity->link_epoch + 1,
        ]);
    });

    expect(fn () => $this->codes->redeem($code, $second))->toThrow(ChannelLinkDenied::class);

    expect(ChannelIdentity::query()->findOrFail($this->identity->getKey())->linked_user_id)
        ->toBe((string) $first->getKey())
        // Rolled back with the failed link: the code was not spent on nothing.
        ->and(ChannelLinkCode::query()->sole()->consumed_at)->toBeNull();
});

it('still links normally when nobody races', function (): void {
    $user = $this->actingAsUser();

    $identity = $this->codes->redeem($this->codes->issue($this->identity), $user);

    expect($identity->linked_user_id)->toBe((string) $user->getKey())
        ->and($identity->link_epoch)->toBe($this->identity->link_epoch + 1)
        ->and(ChannelLinkCode::query()->sole()->consumed_at)->not->toBeNull();
});
