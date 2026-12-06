<?php

declare(strict_types=1);

namespace Pandora\Testing;

use Pandora\Exceptions\PandoraException;

/**
 * Thrown by the contract suite from inside a stream callback, to stand in for
 * a cancelled run.
 *
 * It exists so the suite can assert what matters: an adapter must let a
 * caller's exception travel back out untouched. Wrapping it in a provider
 * error would turn "the user pressed stop" into "the model failed".
 *
 * A `PandoraException`, like every exception this package defines, so it can
 * be classified -- and like the real thing it stands in for, `RunCancelled`.
 * Deliberately NOT a `ProviderException`: adapters re-throw those unchanged,
 * so a double that was one would pass through by being exempt rather than by
 * the adapter leaving a caller's exception alone, and the assertion would
 * prove nothing.
 */
final class StoppedByCaller extends PandoraException
{
    public function __construct(string $message = 'The caller stopped consuming the stream.')
    {
        parent::__construct($message);
    }
}
