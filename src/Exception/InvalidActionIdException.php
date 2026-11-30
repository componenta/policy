<?php

declare(strict_types=1);

namespace Componenta\Policy\Exception;

use InvalidArgumentException;

/** An action identifier cannot be represented consistently as a configuration-map key. */
final class InvalidActionIdException extends InvalidArgumentException implements PolicyExceptionInterface
{
    public function __construct()
    {
        parent::__construct('Policy action IDs must be non-empty strings that PHP does not convert to integer array keys.');
    }
}
