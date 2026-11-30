<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

use Componenta\Policy\ContainsMode;
use Componenta\Policy\Exception\InvalidRoleCollectionException;
use Componenta\Policy\Internal\CollectionElement;

/**
 * Default {@see RoleCollectionInterface} implementation.
 *
 * Represents an ordered set of roles keyed by role name.
 * Adding a role with an existing name replaces the previous role.
 *
 * The interface is read-only; this concrete class additionally exposes
 * {@see self::add()} and {@see self::remove()} for infrastructure use such as
 * ORM hydration, seeders, and fixtures.
 */
final class RoleCollection implements RoleCollectionInterface
{
    /** @var array<array-key, RoleInterface> */
    private array $roles = [];

    /** @param iterable<RoleInterface> $roles */
    public function __construct(iterable $roles = [])
    {
        foreach ($roles as $role) {
            $this->add($role);
        }
    }

    public function add(RoleInterface $role): void
    {
        $this->roles[$role->name] = $role;
    }

    public function remove(RoleInterface|string $role): void
    {
        unset($this->roles[self::roleName($role)]);
    }

    public function contains(
        RoleInterface|RoleCollectionInterface|string $role,
        ContainsMode $mode = ContainsMode::ANY,
    ): bool {
        $snapshot = $this->roles;

        if ($role instanceof RoleCollectionInterface) {
            if ($mode === ContainsMode::ANY) {
                foreach ($role as $item) {
                    if ($this->containsName($snapshot, CollectionElement::role($item)->name)) {
                        return true;
                    }
                }

                return false;
            }

            foreach ($role as $item) {
                if (!$this->containsName($snapshot, CollectionElement::role($item)->name)) {
                    return false;
                }
            }

            return true;
        }

        return $this->containsName($snapshot, self::roleName($role));
    }

    /** @return array<array-key, RoleInterface> */
    public function toArray(): array
    {
        $snapshot = $this->roles;
        foreach ($snapshot as $name => $role) {
            $this->assertName((string) $name, $role);
        }

        return $snapshot;
    }

    /** @return \ArrayIterator<array-key, RoleInterface> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->toArray());
    }

    public function count(): int
    {
        return count($this->roles);
    }

    /** @param array<array-key, RoleInterface> $snapshot */
    private function containsName(array $snapshot, string $name): bool
    {
        if (!isset($snapshot[$name])) {
            return false;
        }

        $this->assertName($name, $snapshot[$name]);

        return true;
    }

    private function assertName(string $registeredName, RoleInterface $role): void
    {
        if ($role->name !== $registeredName) {
            throw new InvalidRoleCollectionException(sprintf(
                'Role name changed while registered under "%s"; remove the original registration before adding the new name.',
                $registeredName,
            ));
        }
    }

    private static function roleName(RoleInterface|string $role): string
    {
        return $role instanceof RoleInterface
            ? $role->name
            : $role;
    }
}
