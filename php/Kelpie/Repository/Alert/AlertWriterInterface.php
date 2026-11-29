<?php

declare(strict_types=1);

namespace Kelpie\Repository\Alert;

use Kelpie\DataTransferObject\AlertState;
use Kelpie\Enum\AlertCause;

/**
 * Opens, claims and closes problems
 *
 * A claim is a random token: the writer sets it only where none is set, and the caller reads the row back to see
 * whether its own token is there. So of two processes at the same moment exactly one posts. A claim that is not
 * finished within two minutes (its process died) may be taken again.
 */
interface AlertWriterInterface
{
    /**
     * Count one more failure, opening the problem when it is new or a closing one
     *
     * @param AlertCause $cause  The problem
     * @param string     $detail What the failure said
     *
     * @return void
     */
    public function recordFailure(AlertCause $cause, string $detail): void;

    /**
     * Claim the post, when none is claimed and the failures have reached the threshold
     *
     * @param AlertCause $cause     The problem
     * @param int        $threshold Failures needed
     * @param string     $claim     The caller's token
     *
     * @return void
     */
    public function claimPost(AlertCause $cause, int $threshold, string $claim): void;

    /**
     * Record that the channel took the post the caller claimed
     *
     * @param AlertCause $cause The problem
     * @param string     $claim The caller's token
     *
     * @return void
     */
    public function markPosted(AlertCause $cause, string $claim): void;

    /**
     * Give back a post claim whose post failed, so the next failure tries again
     *
     * @param AlertCause $cause The problem
     * @param string     $claim The caller's token
     *
     * @return void
     */
    public function releasePost(AlertCause $cause, string $claim): void;

    /**
     * Claim closing the problem as it was read, when nobody has
     *
     * @param AlertState $state The problem as it was read
     * @param string     $claim The caller's token
     *
     * @return void
     */
    public function claimResolve(AlertState $state, string $claim): void;

    /**
     * Give back a closing claim whose recovery post failed, so the next working call tries again
     *
     * @param AlertCause $cause The problem
     * @param string     $claim The caller's token
     *
     * @return void
     */
    public function releaseResolve(AlertCause $cause, string $claim): void;

    /**
     * Delete a problem the caller has claimed closing
     *
     * @param AlertCause $cause The problem
     * @param string     $claim The caller's token
     *
     * @return void
     */
    public function delete(AlertCause $cause, string $claim): void;
}
