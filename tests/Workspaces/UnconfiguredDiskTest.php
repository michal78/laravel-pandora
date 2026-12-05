<?php

declare(strict_types=1);

use Pandora\Exceptions\WorkspaceDenied;
use Pandora\Workspaces\Storage\LocalStorage;
use Pandora\Workspaces\Storage\StorageFactory;
use Pandora\Workspaces\Workspace;
use Pandora\Workspaces\WorkspaceRoots;

/**
 * A disk name with no configured driver is a configuration error, not "local".
 *
 * Both `StorageFactory` and `WorkspaceRoots` read a missing driver as the
 * filesystem. A misspelled bucket (`spcaes` for `spaces`) therefore put a
 * workspace on whichever container served the request -- the silent fallback
 * ADR-0013 rules out, because every other node then reads past the file and
 * nothing about it looks like an error.
 */
it('refuses a workspace whose disk has no configured driver', function (): void {
    /** @var Workspace $workspace */
    $workspace = Workspace::query()->create([
        'name' => 'Scratch', 'slug' => 'scratch-typo',
        'disk' => 'spcaes', 'root_path' => 'workspaces/scratch',
    ]);

    try {
        app(StorageFactory::class)->for($workspace);

        $this->fail('A disk with no configured driver was accepted.');
    } catch (WorkspaceDenied $e) {
        expect($e->reason)->toBe('disk_not_configured')
            ->and($e->getMessage())->toContain('[spcaes]')
            // Classified: an operator fact stays out of what the agent is told.
            ->and($e->userMessage())->not->toContain('spcaes');
    }
});

it('still gives a row with no disk at all the filesystem adapter', function (): void {
    // An empty column predates the reader and has always meant local.
    /** @var Workspace $workspace */
    $workspace = Workspace::query()->create([
        'name' => 'Scratch', 'slug' => 'scratch-legacy',
        'disk' => '', 'root_path' => sys_get_temp_dir(),
    ]);

    expect(app(StorageFactory::class)->for($workspace))->toBeInstanceOf(LocalStorage::class);
});

it('refuses to compose a root on a disk with no configured driver', function (): void {
    config()->set('pandora.workspaces.roots', [
        'bucket' => ['label' => 'Bucket', 'disk' => 'spcaes', 'base_prefix' => 'workspaces'],
    ]);

    $roots = app(WorkspaceRoots::class);

    expect(fn () => $roots->compose($roots->get('bucket'), 'scratch'))
        ->toThrow(WorkspaceDenied::class, 'no driver configured');
});
