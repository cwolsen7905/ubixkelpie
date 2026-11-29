<?php

declare(strict_types=1);

namespace Kelpie\Repository\Alert;

use Kelpie\DataTransferObject\AlertState;
use Kelpie\DataTransferObject\SqlRepository\AlertOptions;
use Kelpie\Enum\AlertCause;
use Kelpie\Repository\Alert\AlertReaderInterface as AlertReader;
use Kelpie\Repository\Alert\AlertWriterInterface as AlertWriter;
use Psr\Log\LoggerInterface as Logger;
use Ubix\Service\Sql\SqlServiceInterface as SqlService;

/**
 * SQL-backed open problems, on `ubixkelpie.alerts`
 *
 * Times are UTC from the database's clock, so every process agrees on when a problem began.
 *
 * @see \Kelpie\Tests\Repository\Alert\AlertSqlRepositoryTest PHPUnit test case
 */
final class AlertSqlRepository implements AlertReader, AlertWriter
{
    private const string COLUMNS = 'cause, failures, first_failure_at, detail, posted_at, posted_by, resolved_by';

    private const int MAX_DETAIL = 500;

    /**
     * A claim not finished in this long is taken to be from a process that died
     */
    private const string STALE = 'UTC_TIMESTAMP() - INTERVAL 2 MINUTE';

    /**
     * Constructor
     *
     * @param Logger     $logger     The Monolog logger
     * @param SqlService $sqlService The SQL service
     */
    public function __construct(
        private Logger $logger,
        private SqlService $sqlService,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function open(array $causes): array
    {
        return array_values($this->query(new AlertOptions($causes)));
    }

    /**
     * {@inheritDoc}
     */
    public function get(AlertCause $cause): ?AlertState
    {
        return $this->query(new AlertOptions([$cause], true))[0] ?? null;
    }

    /**
     * {@inheritDoc}
     *
     * A row a process is closing starts again from this failure. MariaDB applies the assignments left to right, so
     * every IF reads `resolved_by` before the last assignment clears it.
     */
    public function recordFailure(AlertCause $cause, string $detail): void
    {
        $this->sqlService->query(
            'INSERT INTO ubixkelpie.alerts (cause, failures, first_failure_at, last_failure_at, detail)
                VALUES (:cause, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), :detail)
                ON DUPLICATE KEY UPDATE
                    failures = IF(resolved_by IS NULL, failures + 1, 1),
                    first_failure_at = IF(resolved_by IS NULL, first_failure_at, UTC_TIMESTAMP()),
                    posted_at = IF(resolved_by IS NULL, posted_at, NULL),
                    posted_by = IF(resolved_by IS NULL, posted_by, NULL),
                    post_claimed_at = IF(resolved_by IS NULL, post_claimed_at, NULL),
                    last_failure_at = UTC_TIMESTAMP(),
                    detail = VALUES(detail),
                    resolve_claimed_at = NULL,
                    resolved_by = NULL',
            ['cause' => $cause->value, 'detail' => mb_substr($detail, 0, self::MAX_DETAIL)],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function claimPost(AlertCause $cause, int $threshold, string $claim): void
    {
        $this->sqlService->query(
            'UPDATE ubixkelpie.alerts SET posted_by = :claim, post_claimed_at = UTC_TIMESTAMP()
                WHERE cause = :cause AND posted_at IS NULL AND failures >= :threshold
                    AND (posted_by IS NULL OR post_claimed_at < ' . self::STALE . ')
                    AND (resolved_by IS NULL OR resolve_claimed_at < ' . self::STALE . ')',
            ['cause' => $cause->value, 'claim' => $claim, 'threshold' => $threshold],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function markPosted(AlertCause $cause, string $claim): void
    {
        $this->sqlService->query('UPDATE ubixkelpie.alerts SET posted_at = UTC_TIMESTAMP() WHERE cause = :cause AND posted_by = :claim', ['cause' => $cause->value, 'claim' => $claim]);
    }

    /**
     * {@inheritDoc}
     */
    public function releasePost(AlertCause $cause, string $claim): void
    {
        $this->sqlService->query(
            'UPDATE ubixkelpie.alerts SET posted_by = NULL, post_claimed_at = NULL WHERE cause = :cause AND posted_by = :claim AND posted_at IS NULL',
            ['cause' => $cause->value, 'claim' => $claim],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function claimResolve(AlertState $state, string $claim): void
    {
        $this->sqlService->query(
            'UPDATE ubixkelpie.alerts SET resolved_by = :claim, resolve_claimed_at = UTC_TIMESTAMP()
                WHERE cause = :cause AND first_failure_at = :first AND (resolved_by IS NULL OR resolve_claimed_at < ' . self::STALE . ')',
            ['cause' => $state->cause->value, 'claim' => $claim, 'first' => $state->firstFailureAt],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function releaseResolve(AlertCause $cause, string $claim): void
    {
        $this->sqlService->query('UPDATE ubixkelpie.alerts SET resolved_by = NULL, resolve_claimed_at = NULL WHERE cause = :cause AND resolved_by = :claim', ['cause' => $cause->value, 'claim' => $claim]);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(AlertCause $cause, string $claim): void
    {
        $this->sqlService->query('DELETE FROM ubixkelpie.alerts WHERE cause = :cause AND resolved_by = :claim', ['cause' => $cause->value, 'claim' => $claim]);
    }

    /**
     * Query problems
     *
     * @param AlertOptions $options DTO of options to generate the query
     *
     * @return AlertState[]
     */
    private function query(AlertOptions $options): array
    {
        if ($options->causes === []) {
            return [];
        }

        $names      = [];
        $parameters = [];
        foreach (array_values($options->causes) as $i => $cause) {
            $names[]              = ':c' . $i;
            $parameters['c' . $i] = $cause->value;
        }

        $closing = $options->closing ? '' : ' AND (resolved_by IS NULL OR resolve_claimed_at < ' . self::STALE . ')';
        $sql     = 'SELECT ' . self::COLUMNS . ' FROM ubixkelpie.alerts WHERE cause IN (' . implode(', ', $names) . ')' . $closing . ' ORDER BY cause';

        $states = [];
        foreach ($this->sqlService->getRows($sql, $parameters) as $row) {
            $cause = AlertCause::tryFrom((string) $row['cause']);
            if ($cause === null) {
                $this->logger->warning('Unknown alert cause in the table, ignored', ['cause' => $row['cause']]);
                continue;
            }

            $states[] = new AlertState(
                $cause,
                (int) $row['failures'],
                (string) $row['first_failure_at'],
                (string) ($row['detail'] ?? ''),
                $row['posted_at'] !== null,
                $row['posted_by'] === null ? null : (string) $row['posted_by'],
                $row['resolved_by'] === null ? null : (string) $row['resolved_by'],
            );
        }

        return $states;
    }
}
