<?php

declare(strict_types=1);

namespace Componenta\Policy\Exception;

use Componenta\Policy\Actor\HierarchicalRoleInterface;

/** Native hierarchy evaluation requires an explicitly comparable actor role. */
final class UnsupportedRoleHierarchyException extends PolicyException
{
    public function __construct(public readonly string $roleType)
    {
        parent::__construct(sprintf(
            'Actor role of type %s must implement %s when no role hierarchy strategy is configured.',
            $roleType,
            HierarchicalRoleInterface::class,
        ));
    }
}
