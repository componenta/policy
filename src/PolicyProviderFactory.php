<?php

declare(strict_types=1);

namespace Componenta\Policy;

use Componenta\Policy\Internal\ActionId;
use Componenta\Config\ContainerValue;
use Componenta\DI\FactoryInterface;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Internal\PolicyConfiguration;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Psr\Container\ContainerInterface;

/** DI factory that assembles the application's policy providers. */
final class PolicyProviderFactory
{
    public function __invoke(ContainerValue $container): PolicyProviderInterface
    {
        $config = PolicyConfiguration::read($container->config);

        /** @var list<PolicyProviderInterface> $providers */
        $providers = [];

        $policies = $this->configuredPolicies(PolicyConfiguration::value($config, ConfigKey::POLICIES, []));
        if ($policies !== []) {
            $providers[] = new ArrayPolicyProvider($container, $policies);
        }

        foreach ($this->providerClasses(PolicyConfiguration::value($config, ConfigKey::PROVIDERS, [])) as $providerClass) {
            $providers[] = $container->service($providerClass, PolicyProviderInterface::class);
        }

        $factory = $container->service(FactoryInterface::class);
        $providers[] = new AttributePolicyProvider($factory);

        if (count($providers) === 1) {
            return $providers[0];
        }

        return new CompositePolicyProvider($providers);
    }

    /**
     * @return array<string, PolicyInterface|callable(ContainerInterface): PolicyInterface>
     */
    private function configuredPolicies(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidPolicyConfigurationException(sprintf(
                'Policy configuration "%s" must be an array; %s given.',
                ConfigKey::POLICIES,
                get_debug_type($value),
            ));
        }

        $result = [];

        foreach ($value as $actionId => $policy) {
            ActionId::validate((string) $actionId);

            // After validation the key is a string; integer keys are rejected.
            $actionId = (string) $actionId;
            if ($policy instanceof PolicyInterface) {
                $result[$actionId] = $policy;
                continue;
            }

            if (!is_callable($policy)) {
                throw new InvalidPolicyConfigurationException(sprintf(
                    'Configured policy "%s" must implement %s or be callable; %s given.',
                    $actionId,
                    PolicyInterface::class,
                    get_debug_type($policy),
                ));
            }

            /** @var callable(ContainerInterface): PolicyInterface $policy */
            $result[$actionId] = $policy;
        }

        return $result;
    }

    /** @return list<class-string<PolicyProviderInterface>> */
    private function providerClasses(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidPolicyConfigurationException(sprintf(
                'Policy configuration "%s" must be an array; %s given.',
                ConfigKey::PROVIDERS,
                get_debug_type($value),
            ));
        }

        if (!array_is_list($value)) {
            throw new InvalidPolicyConfigurationException(sprintf(
                'Policy configuration "%s" must be a list of provider classes.',
                ConfigKey::PROVIDERS,
            ));
        }

        $result = [];

        foreach ($value as $providerClass) {
            if (!is_string($providerClass)
                || !class_exists($providerClass)
                || !is_a($providerClass, PolicyProviderInterface::class, true)
            ) {
                throw new InvalidPolicyConfigurationException(sprintf(
                    'Configured policy provider must be a class implementing %s; %s given.',
                    PolicyProviderInterface::class,
                    is_string($providerClass) ? $providerClass : get_debug_type($providerClass),
                ));
            }

            $result[] = $providerClass;
        }

        return $result;
    }

}
