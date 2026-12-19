<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * The server accepted SSH but did not finish answering in time (usually just busy).
 * Not the same as "unreachable": callers should wait and retry, not fail.
 */
class SshTimeoutException extends RuntimeException {}
