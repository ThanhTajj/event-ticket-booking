<?php

namespace App\Exceptions;

use RuntimeException;

class CheckInException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $statusCode,
        string $message
    ) {
        parent::__construct($message);
    }
}
