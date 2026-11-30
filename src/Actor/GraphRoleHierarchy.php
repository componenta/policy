<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

use Componenta\Policy\Exception\InvalidPolicyConfigurationException;

/** Strict, transitive, name-based hierarchy over a directed acyclic graph. */
final readonly class GraphRoleHierarchy implements RoleHierarchyInterface
{
    /** @var array<array-key, array<array-key, true>> */
    private array $edges;

    /** @var array<array-key, int> */
    private array $order;

    /**
     * Each edge points from a superior role to a directly inferior role.
     * Targets need not have their own entry. Duplicate edges are idempotent.
     * An empty graph is valid; unknown or incomparable roles never outrank.
     *
     * @param array<array-key, list<string>> $edges Role name => list of inferior role names.
     * @throws InvalidPolicyConfigurationException For malformed lists or any directed cycle.
     */
    public function __construct(array $edges)
    {
        $graph = [];
        $indegree = [];

        foreach ($edges as $superior => $inferiors) {
            if (!is_array($inferiors) || !array_is_list($inferiors)) {
                throw new InvalidPolicyConfigurationException(sprintf(
                    'Inferior roles for "%s" must be a list of role names.',
                    $superior,
                ));
            }

            $graph[$superior] ??= [];
            $indegree[$superior] ??= 0;

            foreach ($inferiors as $inferior) {
                if (!is_string($inferior)) {
                    throw new InvalidPolicyConfigurationException(sprintf(
                        'Inferior role of "%s" must be a string; %s given.',
                        $superior,
                        get_debug_type($inferior),
                    ));
                }

                $graph[$inferior] ??= [];
                $indegree[$inferior] ??= 0;

                if (!isset($graph[$superior][$inferior])) {
                    $graph[$superior][$inferior] = true;
                    ++$indegree[$inferior];
                }
            }
        }

        $pending = [];
        foreach ($indegree as $name => $degree) {
            if ($degree === 0) {
                $pending[] = $name;
            }
        }

        // Kahn's algorithm validates every component and records a topological order.
        $order = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            $order[$name] = count($order);

            foreach ($graph[$name] as $inferior => $_) {
                if (--$indegree[$inferior] === 0) {
                    $pending[] = $inferior;
                }
            }
        }

        if (count($order) !== count($graph)) {
            throw new InvalidPolicyConfigurationException('Role hierarchy graph must not contain directed cycles.');
        }

        $this->edges = $graph;
        $this->order = $order;
    }

    public function outranks(RoleInterface $actor, RoleInterface $target): bool
    {
        if ($actor === $target) {
            return false;
        }

        $from = $actor->name;
        $to = $target->name;
        $targetOrder = $this->order[$to] ?? null;

        if ($targetOrder === null || !isset($this->order[$from]) || $this->order[$from] >= $targetOrder) {
            return false;
        }

        $pending = [$from];
        $visited = [$from => true];

        while ($pending !== []) {
            $name = array_pop($pending);
            $children = $this->edges[$name];

            if (isset($children[$to])) {
                return true;
            }

            foreach ($children as $inferior => $_) {
                // No path can reach the target from a later vertex in topological order.
                if (!isset($visited[$inferior]) && $this->order[$inferior] < $targetOrder) {
                    $visited[$inferior] = true;
                    $pending[] = $inferior;
                }
            }
        }

        return false;
    }
}
