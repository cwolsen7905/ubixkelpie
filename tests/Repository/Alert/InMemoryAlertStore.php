<?php

declare(strict_types=1);

namespace Kelpie\Tests\Repository\Alert;

use Kelpie\DataTransferObject\AlertState;
use Kelpie\Enum\AlertCause;
use Kelpie\Repository\Alert\AlertReaderInterface as AlertReader;
use Kelpie\Repository\Alert\AlertWriterInterface as AlertWriter;

/**
 * An in-memory `alerts` table for tests, with the same claim rules as the SQL one
 */
final class InMemoryAlertStore implements AlertReader, AlertWriter
{
    /**
     * @var array<string, AlertState>
     */
    private array $rows = [];

    private int $clock = 0;

    /**
     * {@inheritDoc}
     */
    public function open(array $causes): array
    {
        $open = [];
        foreach ($causes as $cause) {
            $row = $this->rows[$cause->value] ?? null;
            if ($row !== null && $row->resolvedBy === null) {
                $open[] = $row;
            }
        }

        return $open;
    }

    /**
     * {@inheritDoc}
     */
    public function get(AlertCause $cause): ?AlertState
    {
        return $this->rows[$cause->value] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function recordFailure(AlertCause $cause, string $detail): void
    {
        $old = $this->rows[$cause->value] ?? null;
        if ($old !== null && $old->resolvedBy !== null) {
            $old = null;
        }

        $first = $old->firstFailureAt ?? sprintf('2026-11-29 03:%02d:00', $this->clock);
        $this->clock++;
        $this->rows[$cause->value] = new AlertState(
            $cause,
            ($old->failures ?? 0) + 1,
            $first,
            $detail,
            $old->posted ?? false,
            $old?->postedBy,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function claimPost(AlertCause $cause, int $threshold, string $claim): void
    {
        $row = $this->rows[$cause->value] ?? null;
        if ($row === null || $row->posted || $row->postedBy !== null || $row->resolvedBy !== null || $row->failures < $threshold) {
            return;
        }

        $this->rows[$cause->value] = new AlertState($cause, $row->failures, $row->firstFailureAt, $row->detail, false, $claim);
    }

    /**
     * {@inheritDoc}
     */
    public function markPosted(AlertCause $cause, string $claim): void
    {
        $row = $this->rows[$cause->value] ?? null;
        if ($row !== null && $row->postedBy === $claim) {
            $this->rows[$cause->value] = new AlertState($cause, $row->failures, $row->firstFailureAt, $row->detail, true, $claim, $row->resolvedBy);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function releasePost(AlertCause $cause, string $claim): void
    {
        $row = $this->rows[$cause->value] ?? null;
        if ($row !== null && $row->postedBy === $claim && !$row->posted) {
            $this->rows[$cause->value] = new AlertState($cause, $row->failures, $row->firstFailureAt, $row->detail, false, null, $row->resolvedBy);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function claimResolve(AlertState $state, string $claim): void
    {
        $row = $this->rows[$state->cause->value] ?? null;
        if ($row === null || $row->firstFailureAt !== $state->firstFailureAt || $row->resolvedBy !== null) {
            return;
        }

        $this->rows[$state->cause->value] = new AlertState($row->cause, $row->failures, $row->firstFailureAt, $row->detail, $row->posted, $row->postedBy, $claim);
    }

    /**
     * {@inheritDoc}
     */
    public function releaseResolve(AlertCause $cause, string $claim): void
    {
        $row = $this->rows[$cause->value] ?? null;
        if ($row !== null && $row->resolvedBy === $claim) {
            $this->rows[$cause->value] = new AlertState($cause, $row->failures, $row->firstFailureAt, $row->detail, $row->posted, $row->postedBy);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function delete(AlertCause $cause, string $claim): void
    {
        if (($this->rows[$cause->value] ?? null)?->resolvedBy === $claim) {
            unset($this->rows[$cause->value]);
        }
    }
}
