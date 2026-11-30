<?php

declare(strict_types=1);

namespace Componenta\Policy\Policies;

use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\PolicyInterface;

/**
 * Base class offering common helpers for custom policies.
 *
 * {@see self::deny()} produces a {@see DenyReason} tagged with the current
 * policy class.
 */
abstract class AbstractPolicy implements PolicyInterface
{
    protected function deny(string $value): DenyReason
    {
        return new DenyReason($value, static::class);
    }

}
