<?php

declare(strict_types=1);

namespace Pandora\Context\Providers;

use Pandora\Context\ContextRequest;
use Pandora\Context\ContextSection;
use Pandora\Context\UntrustedBlock;
use Pandora\Contracts\ContextProvider;
use Pandora\Providers\Data\ChatMessage;

/**
 * Time, locale and application name.
 *
 * Deliberately minimal. Anything identifying a user or tenant belongs to a
 * provider that is scoped and redacted, not to a general environment block --
 * and nothing here is serialised from a model.
 */
final class EnvironmentContextProvider implements ContextProvider
{
    public function key(): string
    {
        return 'environment';
    }

    public function provide(ContextRequest $request): ContextSection
    {
        /** @var string $appName */
        $appName = config('app.name', 'Application');

        $runLocale = $request->run->locale();

        $lines = [
            'Application: '.$appName,
            'Current time: '.now()->toIso8601String(),
            'Timezone: '.config('app.timezone'),
            'Locale: '.($runLocale ?? config('app.locale')),
            'Agent: '.$request->agent->name,
        ];

        $messages = [ChatMessage::system(UntrustedBlock::wrap('environment', implode("\n", $lines)))];

        // Outside the untrusted block on purpose: the value is the host's,
        // validated to a strict locale-tag shape, never user text.
        if ($runLocale !== null) {
            $messages[] = ChatMessage::system(
                "Respond in the language of locale \"{$runLocale}\" unless the user explicitly asks for another language.",
            );
        }

        return ContextSection::of($this->key(), $messages);
    }
}
