<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

/** A role that can determine its own strict superiority over another role. */
interface HierarchicalRoleInterface extends RoleInterface
{
    /**
     * Accepts any role implementation, including a non-hierarchical target.
     * Returns false for equal or incomparable roles. Evaluation failures are exceptions,
     * not successful comparisons.
     */
    public function outranks(RoleInterface $other): bool;
}
