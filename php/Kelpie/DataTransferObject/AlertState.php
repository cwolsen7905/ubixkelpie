<?php

declare(strict_types=1);

namespace Kelpie\DataTransferObject;

use Kelpie\Enum\AlertCause;
use Ubix\DataTransferObject\DtoInterface as Dto;

/**
 * One open problem: its row in `alerts`
 *
 * @see \Kelpie\Tests\DataTransferObject\AlertStateTest PHPUnit test case
 */
final readonly class AlertState implements Dto
{
    /**
     * Constructor
     *
     * @param AlertCause $cause          The problem
     * @param int        $failures       Failures since the problem began
     * @param string     $firstFailureAt When the first one happened, UTC, as the database holds it (`Y-m-d H:i:s`)
     * @param string     $detail         What the last failure said, trimmed; empty for nothing
     * @param bool       $posted         Whether the alert has been posted
     * @param ?string    $postedBy       The claim of the process that posts it
     * @param ?string    $resolvedBy     The claim of the process that closes it; set, the problem is over
     */
    public function __construct(
        public AlertCause $cause,
        public int $failures,
        public string $firstFailureAt,
        public string $detail = '',
        public bool $posted = false,
        public ?string $postedBy = null,
        public ?string $resolvedBy = null,
    ) {
    }
}
