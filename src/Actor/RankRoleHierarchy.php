<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

use Componenta\Policy\Exception\InvalidPolicyConfigurationException;

/** Strict, name-based hierarchy over configured integer ranks. */
final readonly class RankRoleHierarchy implements RoleHierarchyInterface
{
    /** @var array<array-key, int> */
    private array $ranks;

    /**
     * Higher ranks have greater authority. Unknown names are incomparable.
     *
     * @param array<array-key, int> $ranks Role name => integer rank (including negative ranks).
     * @throws InvalidPolicyConfigurationException If any rank is not an integer.
     */
    public function __construct(array $ranks)
    {
        $snapshot = [];

        foreach ($ranks as $name => $rank) {
            if (!is_int($rank)) {
                throw new InvalidPolicyConfigurationException(sprintf(
                    'Rank for role "%s" must be an integer; %s given.',
                    $name,
                    get_debug_type($rank),
                ));
            }

            $snapshot[$name] = $rank;
        }

        $this->ranks = $snapshot;
    }

    public function outranks(RoleInterface $actor, RoleInterface $target): bool
    {
        if ($actor === $target) {
            return false;
        }

        $actorRank = $this->ranks[$actor->name] ?? null;
        $targetRank = $this->ranks[$target->name] ?? null;

        return $actorRank !== null && $targetRank !== null && $actorRank > $targetRank;
    }
}
