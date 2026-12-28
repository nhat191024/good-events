<?php

namespace App\Exceptions;

use Exception;

class OtpSendFailedException extends Exception
{
    public function __construct(string $message = '', int $code = 503)
    {
        parent::__construct($message, $code);
    }
}
