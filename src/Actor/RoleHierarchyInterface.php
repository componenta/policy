<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

/** A comparison strategy independent of the concrete role implementations. */
interface RoleHierarchyInterface
{
    /**
     * Accepts any pair of RoleInterface implementations; neither needs native hierarchy.
     * Returns true only for strict superiority of the actor role over the target role.
     * Comparing a role instance with itself always returns false. Equal or
     * incomparable roles return false. Evaluation failures are exceptions.
     */
    public function outranks(RoleInterface $actor, RoleInterface $target): bool;
}
