<?php

declare(strict_types=1);

namespace Componenta\Policy\Policies;

use Closure;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\HierarchicalRoleInterface;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Actor\RoleHierarchyInterface;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyActorException;
use Componenta\Policy\Exception\InvalidPolicyContextAttributeException;
use Componenta\Policy\Exception\MissingPolicyContextAttributeException;
use Componenta\Policy\Exception\UnsupportedRoleHierarchyException;
use Componenta\Policy\Internal\CollectionElement;
use Componenta\Policy\Policies\Internal\RoleSources;

/**
 * Allows the action when one of the actor's roles strictly outranks every
 * target role. An explicit hierarchy strategy has exclusive authority over
 * comparisons. Without one, every actor role must support native comparison
 * before any comparison is made; target roles need only implement RoleInterface.
 * Identical subjects share one role snapshot; shared collections are enumerated
 * once, and a role cannot outrank itself.
 *
 * The target must be supplied in the context under {@see self::ATTR_TARGET}
 * and expose a role or role collection. For role-aware actors and targets
 * exposing both capabilities, both sources participate in the comparison.
 * {@see Guest} is a valid anonymous actor and is denied normally;
 * other actors without a supported role
 * capability are treated as a policy integration error.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class HierarchyPolicy extends AbstractPolicy
{
    public const string ATTR_TARGET = 'target';

    public function __construct(
        private readonly ?RoleHierarchyInterface $hierarchy = null,
    ) {}

    public function enforce(object $actor, ContextInterface $context): true|DenyReason
    {
        if (!$context->hasAttribute(self::ATTR_TARGET)) {
            throw new MissingPolicyContextAttributeException(
                attribute: self::ATTR_TARGET,
                expectedType: RoleAwareInterface::class . '|' . RoleCollectionAwareInterface::class . '|' . RoleInterface::class . '|' . RoleCollectionInterface::class,
            );
        }

        $target = $context->getAttribute(self::ATTR_TARGET);
        $targetSources = RoleSources::extract($target);

        if ($targetSources === null) {
            throw InvalidPolicyContextAttributeException::expected(
                attribute: self::ATTR_TARGET,
                value: $target,
                expectedType: RoleAwareInterface::class . '|' . RoleCollectionAwareInterface::class . '|' . RoleInterface::class . '|' . RoleCollectionInterface::class,
            );
        }

        if ($actor instanceof Guest) {
            return $this->deny('Guest actor has no role hierarchy');
        }

        $sameSubject = $actor === $target;
        $actorSources = $sameSubject ? $targetSources : RoleSources::extract($actor);

        if ($actorSources === null) {
            throw InvalidPolicyActorException::expected(
                actor: $actor,
                expectedType: RoleAwareInterface::class . '|' . RoleCollectionAwareInterface::class . '|' . RoleInterface::class . '|' . RoleCollectionInterface::class,
            );
        }

        // Both source sets retain their collection objects throughout normalization.
        $collectionRoles = [];
        $actorRoles = self::normalizeRoles($actorSources, $collectionRoles);
        $targetRoles = $sameSubject ? $actorRoles : self::normalizeRoles($targetSources, $collectionRoles);

        if ($actorRoles === []) {
            return $this->deny('Actor has no roles to compare');
        }

        if ($targetRoles === []) {
            return $this->deny('Target has no roles to compare');
        }

        if ($this->outranks($actorRoles, $targetRoles)) {
            return true;
        }

        return $this->deny(sprintf(
            'Actor roles "%s" do not outrank target roles "%s"',
            implode(', ', self::roleNames($actorRoles)),
            implode(', ', self::roleNames($targetRoles)),
        ));
    }

    /**
     * @param array{roles: list<RoleInterface>, collections: list<RoleCollectionInterface>} $sources
     * @param array<int, list<RoleInterface>> $collectionRoles Snapshots local to this evaluation.
     * @return list<RoleInterface>
     */
    private static function normalizeRoles(array $sources, array &$collectionRoles): array
    {
        $result = $sources['roles'];
        $seen = [];
        foreach ($result as $role) {
            $seen[spl_object_id($role)] = true;
        }

        foreach ($sources['collections'] as $collection) {
            $id = spl_object_id($collection);
            if (!isset($collectionRoles[$id])) {
                $roles = [];
                foreach ($collection as $role) {
                    $roles[] = CollectionElement::role($role);
                }
                $collectionRoles[$id] = $roles;
            }

            foreach ($collectionRoles[$id] as $role) {
                $roleId = spl_object_id($role);
                if (!isset($seen[$roleId])) {
                    $seen[$roleId] = true;
                    $result[] = $role;
                }
            }
        }

        return $result;
    }

    /**
     * @param list<RoleInterface> $actorRoles
     * @param list<RoleInterface> $targetRoles
     */
    private function outranks(array $actorRoles, array $targetRoles): bool
    {
        if ($this->hierarchy !== null) {
            return self::anyOutranksAll($actorRoles, $targetRoles, $this->hierarchy->outranks(...));
        }

        $comparable = [];
        foreach ($actorRoles as $role) {
            if (!$role instanceof HierarchicalRoleInterface) {
                throw new UnsupportedRoleHierarchyException($role::class);
            }
            $comparable[] = $role;
        }

        return self::anyOutranksAll(
            $comparable,
            $targetRoles,
            static fn (HierarchicalRoleInterface $actor, RoleInterface $target): bool => $actor->outranks($target),
        );
    }

    /**
     * @template TActorRole of RoleInterface
     * @param list<TActorRole> $actorRoles
     * @param list<RoleInterface> $targetRoles
     * @param Closure(TActorRole, RoleInterface): bool $compare
     */
    private static function anyOutranksAll(array $actorRoles, array $targetRoles, Closure $compare): bool
    {
        if ($actorRoles === $targetRoles) {
            return false;
        }

        foreach ($actorRoles as $actorRole) {
            foreach ($targetRoles as $targetRole) {
                if ($actorRole === $targetRole || !$compare($actorRole, $targetRole)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param list<RoleInterface> $roles
     * @return string[]
     */
    private static function roleNames(array $roles): array
    {
        return array_map(
            static fn(RoleInterface $role): string => $role->name,
            $roles,
        );
    }
}
