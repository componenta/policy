<?php

declare(strict_types=1);

namespace Componenta\Policy\Exception;

/** Legacy authorization control must not be supplied through policy data. */
final class ReservedPolicyContextAttributeException extends PolicyException
{
    public function __construct(public readonly string $attribute)
    {
        parent::__construct(sprintf(
            'Policy context attribute "%s" is reserved; configure missing-policy behavior on PolicyEnforcer instead.',
            $attribute,
        ));
    }
}
