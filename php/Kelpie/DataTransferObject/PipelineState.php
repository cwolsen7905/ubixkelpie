<?php

declare(strict_types=1);

namespace Kelpie\DataTransferObject;

use Ubix\DataTransferObject\DtoInterface as Dto;

/**
 * One pipeline of a commit, as Kelpie watches it after a push (`PipelineWatchService` says what it means)
 *
 * @see \Kelpie\Tests\DataTransferObject\PipelineStateTest PHPUnit test case
 */
final readonly class PipelineState implements Dto
{
    /**
     * Constructor
     *
     * @param int    $id         The pipeline ID
     * @param string $status     GitLab's status: created, pending, running, success, failed, canceled, skipped, manual, ...
     * @param string $webUrl     The pipeline's web URL, empty when unknown
     * @param int    $jobs       How many jobs it has; -1 when not read
     * @param string $yamlErrors GitLab's CI configuration errors, empty when none were given
     * @param bool   $started    Whether it ever started
     */
    public function __construct(
        public int $id,
        public string $status,
        public string $webUrl = '',
        public int $jobs = -1,
        public string $yamlErrors = '',
        public bool $started = true,
    ) {
    }
}
