<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An uploaded spreadsheet could not be read. The message is written for the person who uploaded it.
 */
class UnreadableSheet extends RuntimeException {}
