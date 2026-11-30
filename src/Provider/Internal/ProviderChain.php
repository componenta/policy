<?php

declare(strict_types=1);

namespace Componenta\Policy\Provider\Internal;

use Componenta\Policy\Exception\PolicyProviderCapacityException;
use Componenta\Policy\Internal\ActionId;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;

/** @internal Shared registration and cycle validation for built-in provider chains. */
abstract class ProviderChain implements PolicyProviderInterface
{
    private const int MAX_PROVIDER_VISITS = 10_000;
    private const int MAX_CHAIN_DEPTH = 128;
    /** @var list<PolicyProviderInterface> */
    protected array $providers = [];

    /** @param array<array-key, PolicyProviderInterface> $providers Checked in order. */
    final public function __construct(array $providers = [])
    {
        foreach ($providers as $provider) {
            $this->add($provider);
        }
    }

    final public function add(PolicyProviderInterface $provider): void
    {
        $this->assertAcyclic($provider);
        $this->providers[] = $provider;
    }

    final public function prepend(PolicyProviderInterface $provider): void
    {
        $this->assertAcyclic($provider);
        array_unshift($this->providers, $provider);
    }

    final public function provideFor(string $actionId): ?PolicyInterface
    {
        ActionId::validate($actionId);

        // Custom providers can delegate back to a public chain entry point.
        // Keep the active invocations separate for the main execution and each Fiber.
        /** @var \WeakMap<object, array{depth: int, chains: array<int, array<string, true>>}> $active */
        static $active = new \WeakMap();
        static $main = new \stdClass();
        $execution = \Fiber::getCurrent() ?? $main;
        $chain = spl_object_id($this);
        $state = $active[$execution] ?? ['depth' => 0, 'chains' => []];

        if (isset($state['chains'][$chain][$actionId])) {
            throw new InvalidPolicyConfigurationException(sprintf(
                'Recursive policy provider resolution for action "%s".',
                $actionId,
            ));
        }
        if ($state['depth'] >= self::MAX_CHAIN_DEPTH) {
            throw new PolicyProviderCapacityException(sprintf(
                'Policy provider public re-entry nesting exceeds %d levels.',
                self::MAX_CHAIN_DEPTH,
            ));
        }

        ++$state['depth'];
        $state['chains'][$chain][$actionId] = true;
        $active[$execution] = $state;
        unset($state);

        try {
            $remaining = self::MAX_PROVIDER_VISITS;

            return $this->resolve($actionId, $remaining, 1);
        } finally {
            $state = $active[$execution];
            unset($state['chains'][$chain][$actionId]);
            if ($state['chains'][$chain] === []) {
                unset($state['chains'][$chain]);
            }
            if (--$state['depth'] === 0) {
                unset($active[$execution]);
            } else {
                $active[$execution] = $state;
            }
        }
    }

    /** Resolves this chain using the budget of the current root invocation. */
    abstract protected function resolve(string $actionId, int &$remaining, int $depth): ?PolicyInterface;

    final protected function resolveProvider(
        PolicyProviderInterface $provider,
        string $actionId,
        int &$remaining,
        int $depth,
    ): ?PolicyInterface {
        if ($remaining === 0) {
            throw new PolicyProviderCapacityException(sprintf(
                'Policy provider resolution exceeds %d visits.',
                self::MAX_PROVIDER_VISITS,
            ));
        }
        --$remaining;

        if ($provider instanceof self) {
            if ($depth >= self::MAX_CHAIN_DEPTH) {
                throw new PolicyProviderCapacityException(sprintf(
                    'Policy provider chain nesting exceeds %d levels.',
                    self::MAX_CHAIN_DEPTH,
                ));
            }

            return $provider->resolve($actionId, $remaining, $depth + 1);
        }

        return $provider->provideFor($actionId);
    }

    private function assertAcyclic(PolicyProviderInterface $provider): void
    {
        if (!$provider instanceof self) {
            return;
        }

        // Only the new edge can introduce a cycle. Shared subchains are valid.
        $pending = [$provider];
        $visited = [];

        while ($pending !== []) {
            $current = array_pop($pending);

            if ($current === $this) {
                throw new InvalidPolicyConfigurationException('Circular policy provider registration.');
            }

            $id = spl_object_id($current);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;

            foreach ($current->providers as $child) {
                if ($child instanceof self) {
                    $pending[] = $child;
                }
            }
        }
    }
}
