<?php

declare(strict_types=1);

namespace Componenta\Policy\Tests\Fixture;

use Componenta\Policy\Actor\HierarchicalRoleInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;

final readonly class FakeRole implements HierarchicalRoleInterface
{
    public PermissionCollectionInterface $permissions;

    /**
     * @param string[] $permissions
     */
    public function __construct(
        public string $name,
        array $permissions = [],
        private int $rank = 0,
    ) {
        $this->permissions = new PermissionCollection(
            array_map(static fn(string $n): FakePermission => new FakePermission($n), $permissions),
        );
    }

    public function outranks(RoleInterface $other): bool
    {
        $otherRank = $other instanceof self ? $other->rank : 0;

        return $this->rank > $otherRank;
    }
}
