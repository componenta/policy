<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

/**
 * Named set of permissions. Hierarchy is an independent optional capability.
 * The canonical name must remain stable while the role belongs to a collection.
 */
interface RoleInterface extends PermissionAwareInterface
{
    public string $name { get; }
}
