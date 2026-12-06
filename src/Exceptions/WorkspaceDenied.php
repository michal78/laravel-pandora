<?php

declare(strict_types=1);

namespace Pandora\Exceptions;

/**
 * A workspace operation was refused.
 *
 * The message names the relative path, which the caller already supplied, and
 * never the resolved absolute one. Telling an agent that
 * `../../etc/passwd` resolved to `/etc/passwd` confirms the file exists and
 * confirms where the root is -- two facts worth more to an attacker than the
 * refusal costs them.
 */
final class WorkspaceDenied extends PandoraException
{
    public readonly string $reason;

    private function __construct(string $message, string $reason)
    {
        parent::__construct($message);

        $this->reason = $reason;
    }

    public static function path(string $relative, string $reason): self
    {
        return new self(
            "Workspace path [{$relative}] was refused ({$reason}).",
            $reason,
        );
    }

    public static function rootMissing(string $root): self
    {
        return new self(
            "The workspace root [{$root}] does not exist or is not a directory.",
            'root_missing',
        );
    }

    public static function quotaExceeded(string $relative, int $requested, int $quota): self
    {
        return new self(
            "Writing [{$relative}] needs {$requested} more bytes than the workspace quota of {$quota} allows.",
            'quota_exceeded',
        );
    }

    /**
     * The store this workspace lives on could not be reached.
     *
     * A refusal rather than a fallback, and the distinction is the whole of
     * ADR-0013 decision 2: writing somewhere else instead would put the file
     * on exactly one container, where every other node reads past it and
     * nothing about the situation looks like an error.
     *
     * The underlying message is carried for the trace and is not in
     * `userMessage()` -- an endpoint, a bucket name and a signature error are
     * operator facts, and the agent only needs to know it cannot use files
     * right now.
     */
    public static function diskUnavailable(string $disk, string $detail = ''): self
    {
        return new self(
            "The workspace disk [{$disk}] could not be reached."
                .($detail === '' ? '' : " ({$detail})"),
            'disk_unavailable',
        );
    }

    /**
     * A workspace names a disk that `filesystems.php` does not configure.
     *
     * A configuration mistake -- usually a misspelling -- and refused as one.
     * It used to be read as "local", which wrote the workspace to whichever
     * container served the request: the silent fallback ADR-0013 forbids.
     */
    public static function diskNotConfigured(string $disk): self
    {
        return new self(
            "The workspace disk [{$disk}] has no driver configured. Define it under "
                .'filesystems.disks, or correct the disk name.',
            'disk_not_configured',
        );
    }

    /**
     * A workspace was asked for under a root no operator declared.
     *
     * The key is named back because a key is not a path: it is the vocabulary
     * the request was allowed to use, and an operator reading this needs to
     * know which word was not in it. `rootMissing` above is a different fact
     * -- a declared root that has gone away.
     */
    public static function rootNotPermitted(string $key): self
    {
        return new self(
            "No workspace root is configured under the key [{$key}].",
            'root_not_permitted',
        );
    }

    public static function noWorkspace(): self
    {
        return new self(
            'This agent has no workspace, so it can reach no files at all.',
            'no_workspace',
        );
    }

    public function userMessage(): string
    {
        return match ($this->reason) {
            'quota_exceeded' => 'The workspace is full.',
            'disk_unavailable' => 'The workspace storage cannot be reached right now. Try again, or work without files.',
            'disk_not_configured' => 'Workspace storage is not configured correctly. Please contact an administrator.',
            'no_workspace' => 'This agent has no workspace.',
            'root_not_permitted' => 'That storage root is not one an operator has made available.',
            'mime_not_allowed' => 'That kind of file is not allowed in this workspace.',
            default => 'That path is not available in this workspace.',
        };
    }
}
