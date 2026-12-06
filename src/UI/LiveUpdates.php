<?php

declare(strict_types=1);

namespace Pandora\UI;

use Illuminate\Contracts\Config\Repository as Config;
use Pandora\Support\ConfigFlag;

/**
 * Whether the control center updates live over broadcasting, or polls.
 *
 * Live needs two things this package cannot provide on its own: broadcasts
 * being emitted (`realtime.enabled`), and an Echo client on the page. The
 * package ships no JavaScript build (ADR-0011), so the client is the host's --
 * named through `ui.vite` or `ui.head_view`. Without both, every page polls,
 * exactly as it does with no broadcaster at all, because the database is the
 * state and a poll reads all of it.
 *
 * Channel names are built here from `realtime.channel_prefix`, the same value
 * routes/channels.php and PandoraBroadcastEvent use, so a renamed prefix
 * cannot leave the UI subscribed to channels nothing broadcasts on.
 */
final class LiveUpdates
{
    /**
     * The host's Vite entry points that define `window.Echo`.
     *
     * @return list<string>
     */
    public static function viteEntryPoints(): array
    {
        $value = self::config()->get('pandora.ui.vite');

        $entries = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');

        return array_values(array_filter(
            array_map(static fn (mixed $entry): string => is_string($entry) ? trim($entry) : '', $entries),
            static fn (string $entry): bool => $entry !== '',
        ));
    }

    public static function viteBuildDirectory(): ?string
    {
        $value = self::config()->get('pandora.ui.vite_build_directory');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public static function headView(): ?string
    {
        $value = self::config()->get('pandora.ui.head_view');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Whether the host has told the layout how to load an Echo client.
     */
    public static function clientConfigured(): bool
    {
        return self::viteEntryPoints() !== [] || self::headView() !== null;
    }

    public static function broadcasting(): bool
    {
        return ConfigFlag::enabled(self::config(), 'pandora.realtime.enabled', true);
    }

    /**
     * Live updates are on: broadcasts are emitted and a client is loaded.
     */
    public static function enabled(): bool
    {
        return self::broadcasting() && self::clientConfigured();
    }

    public static function pollIntervalMs(): int
    {
        return (int) self::config()->get('pandora.realtime.poll_interval_ms', 2500);
    }

    /**
     * A private channel name as Echo expects it: without the `private-`
     * prefix, which Echo adds itself.
     */
    public static function channel(string $kind, string $id): string
    {
        $prefix = self::config()->get('pandora.realtime.channel_prefix', 'pandora');

        return (is_string($prefix) && $prefix !== '' ? $prefix : 'pandora').'.'.$kind.'.'.$id;
    }

    private static function config(): Config
    {
        return app(Config::class);
    }
}
