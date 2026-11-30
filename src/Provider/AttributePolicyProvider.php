<?php

declare(strict_types=1);

namespace Componenta\Policy\Provider;

use Componenta\Policy\Internal\ActionId;
use Componenta\DI\FactoryInterface;
use Componenta\Policy\Attribute\AllOf;
use Componenta\Policy\Attribute\OneOf;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\Policies\AllOf as AllOfPolicy;
use Componenta\Policy\Policies\OneOf as OneOfPolicy;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Exception\InvalidPolicyFactoryResultException;

/**
 * Discovers policies from PHP attributes.
 *
 * Resolution rules by `actionId` format:
 * - `Class::method` - attributes declared on the method (PHP reflection already
 *   surfaces attributes inherited from a non-overridden parent method);
 * - `Class` - class-level attributes, collected along the whole parent chain.
 *
 * Multiple attributes on one target are combined via {@see AllOfPolicy} (AND)
 * in declaration order.
 * Class-level attributes are never mixed into method-level lookups.
 *
 * Supports three attribute kinds:
 * - instances of {@see PolicyInterface} (used directly);
 * - {@see Policy} and its subclasses (resolved via {@see FactoryInterface} for DI);
 * - {@see AllOf} / {@see OneOf} composites wrapping the above.
 *
 * Attribute instances and factory-backed policies are created on each resolution.
 */
final class AttributePolicyProvider implements PolicyProviderInterface
{
    public function __construct(
        private readonly FactoryInterface $factory,
    ) {}

    public function provideFor(string $actionId): ?PolicyInterface
    {
        ActionId::validate($actionId);

        if (str_contains($actionId, '::')) {
            return $this->discoverFromMethod($actionId);
        }

        $class = self::existingClass($actionId);

        return $class === null ? null : $this->discoverFromClass($class);
    }

    private function discoverFromMethod(string $actionId): ?PolicyInterface
    {
        [$class, $method] = explode('::', $actionId, 2);
        $class = self::existingClass($class);

        if ($class === null) {
            return null;
        }

        try {
            $reflection = new \ReflectionMethod($class, $method);
        } catch (\ReflectionException) {
            return null;
        }

        $policies = $this->extractPolicies($reflection);

        return $policies !== [] ? $this->buildPolicy($policies) : null;
    }

    /**
     * Walks the class and its entire parent chain, so a class-level policy
     * declared on a base class applies to every descendant.
     * Child-declared policies precede inherited ones.
     *
     * @param class-string $class
     */
    private function discoverFromClass(string $class): ?PolicyInterface
    {
        $policies = [];
        $reflection = new \ReflectionClass($class);

        do {
            $policies = [...$policies, ...$this->extractPolicies($reflection)];
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        return $policies !== [] ? $this->buildPolicy($policies) : null;
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionMethod $reflector
     *
     * @return list<PolicyInterface>
     */
    private function extractPolicies(\ReflectionClass|\ReflectionMethod $reflector): array
    {
        $policies = [];

        // Reflection returns attributes in declaration order. Filter before instantiation
        // so unrelated attributes cannot run their constructors.
        foreach ($reflector->getAttributes() as $attribute) {
            $name = $attribute->getName();

            if (is_a($name, PolicyInterface::class, true) || is_a($name, Policy::class, true)) {
                $declaration = $attribute->newInstance();
                if (!$declaration instanceof Policy && !$declaration instanceof PolicyInterface) {
                    throw new InvalidPolicyFactoryResultException('Invalid reflected policy declaration.');
                }
                $policies[] = $this->resolveDeclaration($declaration);
            } elseif (is_a($name, AllOf::class, true) || is_a($name, OneOf::class, true)) {
                $declaration = $attribute->newInstance();
                if (!$declaration instanceof AllOf && !$declaration instanceof OneOf) {
                    throw new InvalidPolicyFactoryResultException('Invalid reflected policy composite.');
                }
                $policies[] = $this->resolveComposite($declaration);
            }
        }

        return $policies;
    }

    private function resolveComposite(AllOf|OneOf $composite): PolicyInterface
    {
        $resolved = array_map(
            fn(Policy|PolicyInterface $policy): PolicyInterface => $this->resolveDeclaration($policy),
            $composite->policies,
        );

        return $composite instanceof AllOf
            ? AllOfPolicy::of($resolved)
            : OneOfPolicy::of($resolved);
    }

    private function resolveDeclaration(Policy|PolicyInterface $policy): PolicyInterface
    {
        if ($policy instanceof PolicyInterface) {
            if ($policy instanceof Policy) {
                throw new InvalidPolicyConfigurationException(sprintf(
                    'Ambiguous policy declaration "%s": use either a direct policy or a policy reference, not both.',
                    $policy::class,
                ));
            }

            return $policy;
        }

        return $this->resolvePolicyReference($policy);
    }

    private function resolvePolicyReference(Policy $policy): PolicyInterface
    {
        if (!is_a($policy->policy, PolicyInterface::class, true)) {
            throw new InvalidPolicyConfigurationException(sprintf(
                'Referenced policy "%s" must implement %s.',
                $policy->policy,
                PolicyInterface::class,
            ));
        }

        $resolved = $this->factory->make($policy->policy, $policy->arguments);

        if (!$resolved instanceof PolicyInterface) {
            throw new InvalidPolicyFactoryResultException(sprintf(
                'Policy factory must return %s, got %s.',
                PolicyInterface::class,
                get_debug_type($resolved),
            ));
        }

        return $resolved;
    }

    /**
     * @return class-string|null
     */
    private static function existingClass(string $class): ?string
    {
        return class_exists($class) ? $class : null;
    }

    /**
     * @param list<PolicyInterface> $policies
     */
    private function buildPolicy(array $policies): PolicyInterface
    {
        if (count($policies) === 1) {
            return $policies[0];
        }

        return AllOfPolicy::of($policies);
    }
}
