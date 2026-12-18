<?php

namespace App\Rehearsal;

use RuntimeException;

/**
 * A rehearsal check did not hold. The message says what was expected and what
 * real Twilio, yap or the robot reported instead.
 */
class RehearsalFailed extends RuntimeException
{
}
