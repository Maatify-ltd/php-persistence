<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Pagination\Repository;

use Closure;
use Maatify\PhpPersistence\Pagination\Exception\SnapshotPaginationException;
use PDOStatement;
use Throwable;

/**
 * @internal Tracks the currently owned statement until its cursor is confirmed closed.
 * Each capability maps the library's own release failures to its exception type.
 * C1 keeps SnapshotPaginationException by default.
 */
final class SnapshotReadResources
{
    private PDOStatement|PaginationStatement|null $statement = null;

    private bool $closeAttempted = false;

    private ?Throwable $releaseFailure = null;

    /** @var Closure(string): Throwable */
    private Closure $failure;

    /** @param (Closure(string): Throwable)|null $failure Builds the capability exception for a library-detected failure. */
    public function __construct(?Closure $failure = null)
    {
        $this->failure = $failure ?? static fn(string $message): Throwable => new SnapshotPaginationException($message);
    }

    /**
     * Registers one statement. An unresolved cursor prevents replacing it with a new one.
     */
    public function track(PDOStatement|PaginationStatement $statement): void
    {
        if ($this->statement !== null) {
            throw ($this->failure)('A snapshot read cursor is still outstanding.');
        }

        $this->statement = $statement;
    }

    /**
     * Attempts to close the tracked cursor once. A failed close remains
     * unconfirmed and cannot be retried by a later cleanup step.
     */
    public function release(): void
    {
        if ($this->statement === null) {
            return;
        }

        if ($this->closeAttempted) {
            throw ($this->failure)('The previous snapshot cursor release was not confirmed.');
        }
        $this->closeAttempted = true;
        try {
            $closed = $this->statement->closeCursor();
        } catch (Throwable $failure) {
            $this->releaseFailure = $failure;

            throw $failure;
        }
        if (! $closed) {
            $this->releaseFailure = ($this->failure)('Could not release snapshot read resources.');

            throw $this->releaseFailure;
        }

        $this->statement = null;
        $this->closeAttempted = false;
    }

    /**
     * The Throwable of the first failed release attempt of the outstanding
     * cursor, or null when no release attempt failed. A later release call
     * never replaces it. Performs no driver call.
     */
    public function releaseFailure(): ?Throwable
    {
        return $this->statement === null ? null : $this->releaseFailure;
    }

    /** Whether a tracked cursor has not been confirmed closed. Performs no driver call. */
    public function isOutstanding(): bool
    {
        return $this->statement !== null;
    }
}
