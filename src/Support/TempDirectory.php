<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Support;

/**
 * Dedicated directory of decrypted uploads (security review L6).
 *
 * The core deletes the files of a request on every exit path; this class adds a shutdown sweep
 * for the files of the current request (fatal errors, killed workers that still run shutdown
 * functions) and the periodic prune of files left by crashed workers.
 */
final class TempDirectory
{
    /** @var array<string, true> */
    private array $tracked = [];
    private bool $shutdownRegistered = false;

    public function __construct(public readonly string $path)
    {
    }

    /**
     * Creates the directory (mode 0700) when needed; returns its path.
     */
    public function ensure(): string
    {
        if (!is_dir($this->path)) {
            @mkdir($this->path, 0700, true);
        }

        return $this->path;
    }

    public function track(string $file): void
    {
        $this->tracked[$file] = true;
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(function (): void {
                $this->sweepTracked();
            });
        }
    }

    /**
     * Deletes the tracked files of the current request (terminate and shutdown).
     */
    public function sweepTracked(): void
    {
        foreach (array_keys($this->tracked) as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tracked = [];
    }

    /**
     * Deletes files older than $minutes; returns how many were deleted.
     */
    public function prune(int $minutes, ?int $now = null): int
    {
        if (!is_dir($this->path)) {
            return 0;
        }
        $limit = ($now ?? time()) - max(0, $minutes) * 60;
        $deleted = 0;
        foreach (new \DirectoryIterator($this->path) as $entry) {
            if ($entry->isFile() && $entry->getMTime() < $limit && @unlink($entry->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
