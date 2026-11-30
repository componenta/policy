<?php

declare(strict_types=1);

use Componenta\Policy\Attribute\AllOf;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeFactory;

#[Deny('parent class restriction')]
class AttributeContractParent
{
    #[Deny('inherited method restriction')]
    public function inherited(): void {}

    #[Deny('parent method restriction')]
    public function overridden(): void {}
}

#[Deny('child class restriction')]
final class AttributeContractChild extends AttributeContractParent
{
    public function overridden(): void {}

    #[Allow]
    public function local(): void {}
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class UnrelatedAttributeContractProbe
{
    public function __construct()
    {
        throw new LogicException('Unrelated attribute must not be instantiated.');
    }
}

#[UnrelatedAttributeContractProbe]
final class AttributeContractUnrelated
{
    #[UnrelatedAttributeContractProbe]
    #[AllOf(new Policy(Deny::class, ['reason' => 'nested reference']), new Allow())]
    public function edit(): void {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final class FailingAttributeContractPolicy implements PolicyInterface
{
    public function __construct()
    {
        throw new RuntimeException('direct attribute construction failed');
    }

    public function enforce(object $actor, ContextInterface $context): true
    {
        return true;
    }
}

#[FailingAttributeContractPolicy]
final class AttributeContractBrokenAction {}

it('keeps class and method resolution separate including inherited and overridden methods', function (): void {
    $provider = new AttributePolicyProvider(new FakeFactory());
    $actor = new stdClass();
    $context = new Context();
    $class = AttributeContractChild::class;
    $classPolicy = $provider->provideFor($class);
    $inheritedPolicy = $provider->provideFor($class . '::inherited');
    $localPolicy = $provider->provideFor($class . '::local');

    expect($classPolicy)->toBeInstanceOf(PolicyInterface::class)
        ->and($inheritedPolicy)->toBeInstanceOf(PolicyInterface::class)
        ->and($localPolicy)->toBeInstanceOf(PolicyInterface::class)
        ->and($provider->provideFor($class . '::overridden'))->toBeNull();

    $classDenial = $classPolicy->enforce($actor, $context);
    $inheritedDenial = $inheritedPolicy->enforce($actor, $context);
    expect($classDenial)->toBeInstanceOf(DenyReason::class)
        ->and($classDenial->value)->toBe('child class restriction')
        ->and($inheritedDenial)->toBeInstanceOf(DenyReason::class)
        ->and($inheritedDenial->value)->toBe('inherited method restriction')
        ->and($localPolicy->enforce($actor, $context))->toBeTrue();
});

it('ignores unrelated attribute constructors and resolves mixed direct and referenced policies inside AND', function (): void {
    $provider = new AttributePolicyProvider(new FakeFactory());
    $class = AttributeContractUnrelated::class;
    expect($provider->provideFor($class))->toBeNull();

    $policy = $provider->provideFor($class . '::edit');
    expect($policy)->toBeInstanceOf(PolicyInterface::class);
    $decision = $policy->enforce(new stdClass(), new Context());
    expect($decision)->toBeInstanceOf(DenyReason::class)
        ->and($decision->value)->toBe('nested reference')
        ->and($decision->policyClass)->toBe(Deny::class);
});

it('never converts a direct attribute construction error into a permissive missing-policy decision', function (): void {
    $enforcer = new PolicyEnforcer(new AttributePolicyProvider(new FakeFactory()), behavior: MissingPolicyBehavior::ALLOW);
    expect(fn () => $enforcer->can(AttributeContractBrokenAction::class, new stdClass()))
        ->toThrow(RuntimeException::class, 'direct attribute construction failed');
});
