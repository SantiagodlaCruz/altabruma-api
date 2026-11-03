<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class InvalidWebhookSignatureException extends Exception
{
    public function __construct(
        string $message = 'Firma criptográfica de webhook inválida o ausente.',
        int $code = 400,
        ?Exception $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}

