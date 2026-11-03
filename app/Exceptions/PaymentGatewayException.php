<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class PaymentGatewayException extends Exception
{
    public function __construct(
        string $message = 'Error en el procesamiento con la pasarela de pagos.',
        int $code = 402,
        ?Exception $previous = null,
        public readonly ?array $gatewayResponse = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}

