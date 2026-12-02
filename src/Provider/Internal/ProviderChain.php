<?php

declare(strict_types=1);

namespace Componenta\Policy\Provider\Internal;

use Componenta\Policy\Internal\ActionId;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;

/** @internal Shared registration and cycle validation for built-in provider chains. */
abstract class ProviderChain implements PolicyProviderInterface
{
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

        // A custom provider may call a public chain entry point while resolving.
        // Share the scope in that execution, not across unrelated Fibers or calls.
        /** @var \WeakMap<object, ResolutionScope> $scopes */
        static $scopes = new \WeakMap();
        /** @var \stdClass $main */
        static $main = new \stdClass();
        $execution = \Fiber::getCurrent() ?? $main;
        $scope = $scopes[$execution] ?? null;

        if ($scope !== null) {
            // Count delegation back into a chain even if the chain is empty.
            $scope->visit();

            return $this->resolveInScope($actionId, $scope);
        }

        $scope = new ResolutionScope();
        $scopes[$execution] = $scope;
        try {
            return $this->resolveInScope($actionId, $scope);
        } finally {
            unset($scopes[$execution]);
        }
    }

    private function resolveInScope(string $actionId, ResolutionScope $scope): ?PolicyInterface
    {
        $id = $scope->enter($this, $actionId);
        try {
            return $this->resolve($actionId, $scope);
        } finally {
            $scope->leave($id, $actionId);
        }
    }

    /** Resolves this chain using the scope of the current root invocation. */
    abstract protected function resolve(string $actionId, ResolutionScope $scope): ?PolicyInterface;

    final protected function resolveProvider(
        PolicyProviderInterface $provider,
        string $actionId,
        ResolutionScope $scope,
    ): ?PolicyInterface {
        $scope->visit();

        return $provider instanceof self
            ? $provider->resolveInScope($actionId, $scope)
            : $provider->provideFor($actionId);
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
