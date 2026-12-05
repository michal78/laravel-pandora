<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Pandora\Audit\AuditLogger;
use Pandora\Exceptions\WorkspaceDenied;
use Pandora\Tests\Support\MakesWorkspaces;
use Pandora\Workspaces\Denials;
use Pandora\Workspaces\Storage\ObjectStorage;
use Pandora\Workspaces\Workspace;

/**
 * A prefix is not a file, for every operation that reads or removes one.
 *
 * `ObjectStorage::read()` asked `exists()`, which is Flysystem's `has()` and
 * answers true for a prefix as well as an object. Reading a "folder" therefore
 * passed the check and returned '' -- an empty file that does not exist. The
 * same check guarded `stream()`, `size()` and `delete()`. `isFile()` had
 * already been fixed for this; the operations beside it had not.
 *
 * Two legs. The contract leg runs against a real S3-compatible endpoint or
 * skips (MakesWorkspaces). The second wraps `Storage::fake()` in the object
 * adapter: that is the local driver, which proves nothing about S3 in
 * general, but its `exists()` has exactly the same prefix-is-true answer, so
 * it exercises THIS check on every run rather than only where MinIO is up.
 */
uses(MakesWorkspaces::class);

it('refuses to read, stream or delete a prefix on a real object store', function (): void {
    [, $storage] = $this->objectWorkspace();

    $storage->write('reports/q1.txt', 'first quarter');

    expect(fn () => $storage->read('reports'))->toThrow(WorkspaceDenied::class)
        ->and(fn () => $storage->stream('reports'))->toThrow(WorkspaceDenied::class)
        ->and(fn () => $storage->delete('reports'))->toThrow(WorkspaceDenied::class)
        ->and($storage->size('reports'))->toBe(0)
        ->and($storage->read('reports/q1.txt'))->toBe('first quarter');
});

it('refuses to read a prefix through the object adapter\'s own check', function (): void {
    Storage::fake('pandora_prefix_probe');

    /** @var Workspace $workspace */
    $workspace = Workspace::query()->create([
        'name' => 'Scratch', 'slug' => 'scratch-prefix',
        'disk' => 'pandora_prefix_probe', 'root_path' => 'ws-prefix',
    ]);

    $storage = new ObjectStorage(
        $workspace,
        Storage::disk('pandora_prefix_probe'),
        new Denials($workspace, app(AuditLogger::class)),
    );

    $storage->write('reports/q1.txt', 'first quarter');

    expect(fn () => $storage->read('reports'))->toThrow(WorkspaceDenied::class)
        ->and(fn () => $storage->stream('reports'))->toThrow(WorkspaceDenied::class)
        ->and(fn () => $storage->delete('reports'))->toThrow(WorkspaceDenied::class)
        ->and($storage->size('reports'))->toBe(0)
        ->and($storage->read('reports/q1.txt'))->toBe('first quarter');
});
