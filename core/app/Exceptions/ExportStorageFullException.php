<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Stored request log exports have reached their total size limit, or the disk is short of room for one more. */
final class ExportStorageFullException extends HttpException
{
    public function __construct()
    {
        parent::__construct(503, 'There is no room for another export right now. Try again after older exports expire.');
    }
}
