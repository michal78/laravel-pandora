<?php

declare(strict_types=1);

use Pandora\Memory\Embeddings\HashEmbeddingProvider;
use Pandora\Support\ConfigFlag;

/**
 * Configuration as env() actually delivers it.
 *
 * env() converts `true`/`false`/`null`/`empty` and nothing else: `1`, `on`,
 * `512` all arrive as strings. Code that compared or typed them as if they
 * were already booleans or integers misread them.
 */
it('builds the hash embedder from a dimensions value env() left as a string', function (): void {
    // Under strict types the constructor rejected '64' with a TypeError.
    config()->set('pandora.memory.embeddings.dimensions', '64');
    app()->forgetInstance(HashEmbeddingProvider::class);

    expect(app(HashEmbeddingProvider::class)->dimensions())->toBe(64);
});

it('reads boolean switches with PHP filter semantics', function (mixed $value, bool $expected): void {
    expect(ConfigFlag::cast($value, ! $expected))->toBe($expected);
})->with([
    'true' => [true, true],
    'string 1' => ['1', true],
    'int 1' => [1, true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'false' => [false, false],
    'string 0' => ['0', false],
    'off' => ['off', false],
    'empty' => ['', false],
]);

it('falls back to the default for a value that is not a switch at all', function (): void {
    expect(ConfigFlag::cast('enabled-ish', true))->toBeTrue()
        ->and(ConfigFlag::cast('enabled-ish', false))->toBeFalse()
        ->and(ConfigFlag::cast(null, true))->toBeTrue()
        ->and(ConfigFlag::cast(['x'], false))->toBeFalse();
});
