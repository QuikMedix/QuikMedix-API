<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A PDF is built in a way the stamper does not write to: protected with a password, or without a
 * page it can find. The message says which, for the log.
 */
class CannotStampPdf extends RuntimeException {}
