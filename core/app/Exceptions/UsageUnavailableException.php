<?php

namespace App\Exceptions;

use RuntimeException;

/** The dedicated usage database cannot be reached. Control-plane state is unaffected. */
class UsageUnavailableException extends RuntimeException {}
