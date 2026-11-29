<?php

declare(strict_types=1);

namespace Kelpie\Repository\Alert;

use Kelpie\DataTransferObject\AlertState;
use Kelpie\Enum\AlertCause;

/**
 * The open problems, one row per cause, kept across jobs and processes
 */
interface AlertReaderInterface
{
    /**
     * The open problems among these causes (not the ones a process is closing)
     *
     * @param AlertCause[] $causes The causes
     *
     * @return list<AlertState>
     */
    public function open(array $causes): array;

    /**
     * One cause's row, open or being closed
     *
     * @param AlertCause $cause The cause
     *
     * @return ?AlertState Null when there is no row
     */
    public function get(AlertCause $cause): ?AlertState;
}
