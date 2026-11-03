<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class InsufficientCoffeeStockException extends Exception
{
    public function __construct(
        string $message = 'Stock insuficiente de café o insumos para completar la operación.',
        int $code = 422,
        ?Exception $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}

