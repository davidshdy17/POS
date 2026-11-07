<?php

namespace App\Exceptions;

use RuntimeException;

class SyncConflict extends RuntimeException
{
    public function __construct(public string $reason, string $message, public array $details = [])
    {
        parent::__construct($message);
    }
}
