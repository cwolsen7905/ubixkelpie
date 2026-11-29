<?php

declare(strict_types=1);

namespace Kelpie\DataTransferObject\SqlRepository;

use Kelpie\Enum\AlertCause;
use Ubix\DataTransferObject\DtoInterface as Dto;

/**
 * Criteria for finding problems: the causes asked for, and whether to include ones a process is closing
 *
 * @see \Kelpie\Tests\DataTransferObject\SqlRepository\AlertOptionsTest PHPUnit test case
 */
final readonly class AlertOptions implements Dto
{
    /**
     * Constructor
     *
     * @param AlertCause[] $causes  The causes
     * @param bool         $closing Include the rows a process has claimed closing
     */
    public function __construct(
        public array $causes = [],
        public bool $closing = false,
    ) {
    }
}
