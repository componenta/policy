<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\DI\FactoryInterface;
use Componenta\Policy\ConfigKey;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\PolicyProviderFactory;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeActor;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeFactory;
use Componenta\Policy\Tests\Fixture\FakeRole;

function policyProviderContainerValue(mixed $policyConfig = []): ContainerValue
{
    return new ContainerValue(
        new FakeContainer([
            FactoryInterface::class => new FakeFactory(),
        ]),
        new Config([ConfigKey::POLICY => $policyConfig], new \Componenta\Config\Environment([])),
    );
}

describe('PolicyProviderFactory', function () {
    it('creates the attribute provider without an app path resolver', function () {
        $provider = (new PolicyProviderFactory())(policyProviderContainerValue());

        expect($provider)->toBeInstanceOf(AttributePolicyProvider::class);
    });

    it('rejects invalid custom provider configuration eagerly', function (): void {
        expect(fn () => (new PolicyProviderFactory())(policyProviderContainerValue([
            ConfigKey::PROVIDERS => [stdClass::class],
        ])))->toThrow(InvalidArgumentException::class, 'PolicyProviderInterface');
    });

    it('validates configured policy factory results', function (): void {
        $provider = (new PolicyProviderFactory())(policyProviderContainerValue([
            ConfigKey::POLICIES => [
                'broken' => static fn () => new stdClass(),
            ],
        ]));

        expect(fn () => $provider->provideFor('broken'))
            ->toThrow(\Componenta\Policy\Exception\InvalidPolicyFactoryResultException::class, 'must return');
    });
});

it('rejects explicitly malformed policy sections instead of converting them to arrays', function (): void {
    foreach ([null, false, true, 0, 12, '', 'invalid', new stdClass()] as $value) {
        expect(fn () => (new PolicyProviderFactory())(policyProviderContainerValue($value)))
            ->toThrow(InvalidArgumentException::class, 'Policy configuration "policy" must be an array');
    }
});

it('rejects explicit null policy maps and provider lists even with permissive fallback configured', function (): void {
    foreach ([ConfigKey::POLICIES, ConfigKey::PROVIDERS] as $key) {
        expect(fn () => (new PolicyProviderFactory())(policyProviderContainerValue([
            $key => null,
            ConfigKey::MISSING_POLICY_BEHAVIOR => \Componenta\Policy\MissingPolicyBehavior::ALLOW,
        ])))->toThrow(InvalidArgumentException::class, sprintf('Policy configuration "%s" must be an array', $key));
    }
});

it('preserves defaults for an absent policy section and explicit empty lists', function (): void {
    $services = policyProviderContainerValue()->container;
    $factory = new PolicyProviderFactory();

    expect($factory(new ContainerValue($services, new Config([], new \Componenta\Config\Environment([])))))
        ->toBeInstanceOf(AttributePolicyProvider::class)
        ->and($factory(policyProviderContainerValue([
            ConfigKey::POLICIES => [],
            ConfigKey::PROVIDERS => [],
        ])))->toBeInstanceOf(AttributePolicyProvider::class);
});


it('rejects invalid configuration map action identifiers instead of treating numeric keys as a list', function (string $action): void {
    expect(fn () => (new PolicyProviderFactory())(policyProviderContainerValue([
        ConfigKey::POLICIES => [$action => new Allow()],
    ])))->toThrow(\Componenta\Policy\Exception\InvalidActionIdException::class);
})->with(['', '0', '42', '-1']);

it('preserves string identifiers that PHP does not convert to integer keys', function (): void {
    $policy = new Allow();
    $provider = (new PolicyProviderFactory())(policyProviderContainerValue([
        ConfigKey::POLICIES => ['042' => $policy, 'posts.read' => $policy],
    ]));
    expect($provider->provideFor('042'))->toBe($policy)
        ->and($provider->provideFor('posts.read'))->toBe($policy);
});


it('reports identical lazy factory-result errors through configured and direct providers', function (): void {
    $factory = static fn () => new stdClass();
    $configured = (new PolicyProviderFactory())(policyProviderContainerValue([
        ConfigKey::POLICIES => ['broken' => $factory],
    ]));
    $direct = new \Componenta\Policy\Provider\ArrayPolicyProvider(new FakeContainer(), ['broken' => $factory]);

    foreach ([$configured, $direct] as $provider) {
        expect(fn () => $provider->provideFor('broken'))
            ->toThrow(\Componenta\Policy\Exception\InvalidPolicyFactoryResultException::class);
    }
});


#[\Componenta\Policy\Policies\Deny('attribute denial')]
final class ConfiguredPolicyPriorityTarget {}

final class ConfiguredPolicyPriorityProvider implements \Componenta\Policy\PolicyProviderInterface
{
    public array $calls = [];
    public function provideFor(string $actionId): ?\Componenta\Policy\PolicyInterface
    {
        $this->calls[] = $actionId;

        return $actionId === ConfiguredPolicyPriorityTarget::class
            ? new \Componenta\Policy\Policies\Deny('custom provider denial')
            : null;
    }
}

it('keeps configured maps, custom providers and native attributes in documented priority order', function (): void {
    $custom = new ConfiguredPolicyPriorityProvider();
    $factory = new FakeFactory();
    $services = new FakeContainer([
        FactoryInterface::class => $factory,
        ConfiguredPolicyPriorityProvider::class => $custom,
    ]);
    $action = ConfiguredPolicyPriorityTarget::class;
    $resolve = static fn (array $config) => (new PolicyProviderFactory())(new ContainerValue(
        $services,
        new Config([ConfigKey::POLICY => $config], new \Componenta\Config\Environment([])),
    ));
    $actor = new stdClass();
    $context = new Context();

    $mapped = $resolve([
        ConfigKey::POLICIES => [$action => new Allow()],
        ConfigKey::PROVIDERS => [ConfiguredPolicyPriorityProvider::class],
    ]);
    expect($mapped->provideFor($action)?->enforce($actor, $context))->toBeTrue()
        ->and($custom->calls)->toBe([]);

    $customOnly = $resolve([ConfigKey::PROVIDERS => [ConfiguredPolicyPriorityProvider::class]]);
    $customResult = $customOnly->provideFor($action)?->enforce($actor, $context);
    expect($customResult)->toBeInstanceOf(\Componenta\Policy\Exception\DenyReason::class)
        ->and($customResult->value)->toBe('custom provider denial')
        ->and($custom->calls)->toBe([$action]);

    $attribute = $resolve([])->provideFor($action)?->enforce($actor, $context);
    expect($attribute)->toBeInstanceOf(\Componenta\Policy\Exception\DenyReason::class)
        ->and($attribute->value)->toBe('attribute denial');
});
