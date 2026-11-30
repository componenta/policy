<?php

declare(strict_types=1);

namespace Componenta\Policy\Internal;

use Componenta\Policy\Exception\InvalidActionIdException;

/** @internal Common action identity validation for resolution and registration. */
final class ActionId
{
    public static function validate(string $actionId): void
    {
        if ($actionId === '' || (string) (int) $actionId === $actionId) {
            throw new InvalidActionIdException();
        }
    }

    private function __construct() {}
}
