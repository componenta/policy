<?php

declare(strict_types=1);

namespace Componenta\Policy\Provider;

use Componenta\Policy\Policies\AllOf;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\Internal\ProviderChain;
use Componenta\Policy\Provider\Internal\ResolutionScope;

/**
 * Chains providers and combines every matching policy with AND semantics.
 *
 * Unlike {@see CompositePolicyProvider}, this provider does not stop at the
 * first match. It asks every provider for the action policy and returns:
 * - null when no provider has a policy;
 * - the single found policy as-is;
 * - {@see AllOf} when multiple policies are found.
 *
 * {@see self::add()} / {@see self::prepend()} mutate the chain and are intended
 * for bootstrap wiring only; concurrent access during request handling is not supported.
 */
final class AllOfPolicyProvider extends ProviderChain
{
    protected function resolve(string $actionId, ResolutionScope $scope): ?PolicyInterface
    {
        $policies = [];

        foreach ($this->providers as $provider) {
            $policy = $this->resolveProvider($provider, $actionId, $scope);

            if ($policy !== null) {
                $policies[] = $policy;
            }
        }

        return match (count($policies)) {
            0 => null,
            1 => $policies[0],
            default => AllOf::of($policies),
        };
    }
}
