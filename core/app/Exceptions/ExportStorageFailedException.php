<?php

namespace App\Exceptions;

use RuntimeException;

/** An export file could not be written, synced, or moved into place at the size that was counted. */
final class ExportStorageFailedException extends RuntimeException {}
