<?php

namespace App\Exceptions\Assistant;

use RuntimeException;

/**
 * A report the assistant asked for could not be produced.
 *
 * Separates a fault inside PullLens from a failure of the AI provider, so the user is
 * not sent to check provider settings that are fine.
 */
class ReportDataUnavailableException extends RuntimeException {}
