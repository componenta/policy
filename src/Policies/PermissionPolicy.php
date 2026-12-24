<?php

declare(strict_types=1);

namespace Componenta\Policy\Policies;

use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\ContainsMode;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyActorException;
use Componenta\Policy\Internal\CollectionElement;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Permission\PermissionInterface;
use Componenta\Policy\Policies\Internal\RoleSources;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;

/**
 * Checks the actor against the required permissions in
 * {@see ContainsMode::ALL} (AND) or {@see ContainsMode::ANY} (OR) mode.
 *
 * The actor may expose permissions directly ({@see PermissionAwareInterface}),
 * through a single role ({@see RoleAwareInterface}), through a role collection
 * ({@see RoleCollectionAwareInterface}), or be a role collection directly.
 * Permissions are matched against the union of all discovered sources. Each
 * distinct role instance supplies permissions once, and each distinct permission
 * collection is inspected once per evaluation.
 *
 * {@see Guest} is a valid anonymous actor and is denied normally. Other actor
 * objects that expose none of the supported permission/role capabilities are
 * treated as a policy integration error.
 *
 * Applicable directly as a PHP attribute.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class PermissionPolicy extends AbstractPolicy
{
    /** @var array<array-key, false> Immutable required name index. */
    private readonly array $permissions;

    /**
     * @param PermissionInterface|PermissionCollectionInterface|array<array-key, mixed> $permissions
     *
     * @throws InvalidPolicyConfigurationException If the permission list is empty or contains invalid values.
     */
    public function __construct(
        PermissionInterface|PermissionCollectionInterface|array $permissions,
        private readonly ContainsMode $mode = ContainsMode::ALL,
    ) {
        $this->permissions = array_fill_keys(self::permissionNames($permissions), false);

        if ($this->permissions === []) {
            throw new InvalidPolicyConfigurationException('PermissionPolicy requires at least one permission.');
        }
    }

    public function enforce(object $actor, ContextInterface $context): true|DenyReason
    {
        if ($actor instanceof Guest) {
            return $this->deny('Guest actor has no permissions');
        }

        $matched = $this->matchPermissions($actor);

        if ($matched === null) {
            throw InvalidPolicyActorException::expected(
                actor: $actor,
                expectedType: PermissionAwareInterface::class . '|' . RoleAwareInterface::class . '|' . RoleCollectionAwareInterface::class . '|' . RoleCollectionInterface::class,
            );
        }

        if ($this->mode === ContainsMode::ANY) {
            return $matched !== []
                ? true
                : $this->deny('Requires at least one of permissions: ' . implode(', ', array_keys($this->permissions)));
        }

        $missing = array_keys($matched, false, true);

        return $missing === []
            ? true
            : $this->deny('Missing required permissions: ' . implode(', ', $missing));
    }

    /** @return array<array-key, bool>|null */
    private function matchPermissions(object $actor): ?array
    {
        $sources = RoleSources::extract($actor);
        if (!$actor instanceof PermissionAwareInterface && $sources === null) {
            return null;
        }

        // ANY needs only the matching keys; ALL tracks missing requirements as well.
        $matches = $this->mode === ContainsMode::ANY ? [] : $this->permissions;
        $visited = [];
        $visitedRoles = [];

        if ($actor instanceof PermissionAwareInterface) {
            $this->matchCollection($matches, $visited, $actor->permissions);
            if ($actor instanceof RoleInterface) {
                $visitedRoles[spl_object_id($actor)] = $actor;
            }
        }

        if ($sources !== null) {
            foreach ($sources['roles'] as $role) {
                $this->matchRole($matches, $visited, $visitedRoles, $role);
            }

            foreach ($sources['collections'] as $collection) {
                foreach ($collection as $role) {
                    $this->matchRole($matches, $visited, $visitedRoles, CollectionElement::role($role));
                }
            }
        }

        return $matches;
    }

    /**
     * @param array<array-key, bool> $matches
     * @param array<int, PermissionCollectionInterface> $visited
     * @param array<int, RoleInterface> $visitedRoles
     */
    private function matchRole(
        array &$matches,
        array &$visited,
        array &$visitedRoles,
        RoleInterface $role,
    ): void {
        $id = spl_object_id($role);
        if (isset($visitedRoles[$id])) {
            return;
        }

        // Retain the role itself: the same instance may occur in multiple sources,
        // and a lazy collection may otherwise release a role and reuse its ID.
        $visitedRoles[$id] = $role;
        $this->matchCollection($matches, $visited, $role->permissions);
    }

    /**
     * @param array<array-key, bool> $matches
     * @param array<int, PermissionCollectionInterface> $visited
     */
    private function matchCollection(array &$matches, array &$visited, PermissionCollectionInterface $source): void
    {
        $id = spl_object_id($source);
        if (isset($visited[$id])) {
            return;
        }

        // Retain the collection until the evaluation ends so IDs cannot be reused.
        $visited[$id] = $source;

        if ($source instanceof PermissionCollection) {
            // The built-in collection validates all indexed names on export.
            // Iterate the smaller of the two maps. In particular, avoid scanning
            // all required permissions again for each small role collection.
            $held = $source->toArray();
            if ($this->mode === ContainsMode::ANY) {
                // The entire collection was validated above; no more matching is
                // needed after the first positive result.
                if ($matches !== []) {
                    return;
                }

                $smaller = $held;
                $larger = $this->permissions;
                if (count($smaller) > count($larger)) {
                    $smaller = $this->permissions;
                    $larger = $held;
                }
                foreach ($smaller as $name => $_) {
                    if (isset($larger[$name])) {
                        $matches[$name] = true;
                        break;
                    }
                }

                return;
            }
            if (count($held) <= count($this->permissions)) {
                foreach ($held as $name => $permission) {
                    if (isset($this->permissions[$name])) {
                        $matches[$name] = true;
                    }
                }
            } else {
                foreach ($this->permissions as $name => $_) {
                    if (!($matches[$name] ?? false) && isset($held[$name])) {
                        $matches[$name] = true;
                    }
                }
            }

            return;
        }

        // Custom collections retain full element validation and matching by name.
        foreach ($source as $permission) {
            $name = CollectionElement::permission($permission)->getName();
            if (isset($this->permissions[$name])) {
                $matches[$name] = true;
            }
        }
    }

    /**
     * @param PermissionInterface|PermissionCollectionInterface|array<array-key, mixed> $permissions
     * @return list<string>
     */
    private static function permissionNames(
        PermissionInterface|PermissionCollectionInterface|array $permissions,
    ): array {
        if ($permissions instanceof PermissionInterface) {
            return [$permissions->getName()];
        }

        if ($permissions instanceof PermissionCollection) {
            // Its export validates the canonical names. Do not read them again.
            return array_map(static fn (int|string $name): string => (string) $name, array_keys($permissions->toArray()));
        }

        if (is_array($permissions)) {
            // Detach caller-owned slots before any getName() callback can change them.
            $validated = [];
            foreach ($permissions as $permission) {
                if (!$permission instanceof PermissionInterface) {
                    throw new InvalidPolicyConfigurationException('PermissionPolicy expects permissions to implement PermissionInterface.');
                }
                $validated[] = $permission;
            }

            return array_map(static fn (PermissionInterface $permission): string => $permission->getName(), $validated);
        }

        $names = [];
        foreach ($permissions as $permission) {
            $names[] = CollectionElement::permission($permission)->getName();
        }

        return $names;
    }
}
