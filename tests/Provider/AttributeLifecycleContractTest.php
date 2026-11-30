<?php

declare(strict_types=1);

use Componenta\DI\FactoryInterface;
use Componenta\Policy\Attribute\AllOf;
use Componenta\Policy\Attribute\OneOf;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\AccessDenied;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyFactoryResultException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeFactory;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class LifecycleStatefulAttribute implements PolicyInterface
{
    private int $evaluations = 0;

    public function __construct(private readonly string $operation) {}

    public function enforce(object $actor, ContextInterface $context): true|DenyReason
    {
        return ++$this->evaluations === 1 && $context->getAttribute('operation') === $this->operation
            ? true : new DenyReason('Wrong operation or repeated evaluation', self::class);
    }
}

#[LifecycleStatefulAttribute('publish')]
final class LifecycleDirectAction
{
    #[Policy(LifecycleStatefulAttribute::class, ['operation' => 'publish'])]
    public function referenced(): void {}
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class LifecycleRequireOperation extends Policy
{
    public function __construct(string $operation)
    {
        parent::__construct(LifecycleOperationPolicy::class, ['operation' => $operation]);
    }
}

final readonly class LifecycleOperationPolicy implements PolicyInterface
{
    public function __construct(private string $operation) {}

    public function enforce(object $actor, ContextInterface $context): true|DenyReason
    {
        return $context->getAttribute($this->operation) === true
            ? true : new DenyReason('Missing ' . $this->operation, self::class);
    }
}

final class LifecycleCompositeActions
{
    #[LifecycleRequireOperation('read')]
    #[LifecycleRequireOperation('write')]
    public function required(): void {}

    #[OneOf(new LifecycleRequireOperation('read'), new LifecycleOperationPolicy('write'))]
    public function alternative(): void {}

    #[OneOf(new Allow(), new Policy(LifecycleOperationPolicy::class, ['operation' => 'write']))]
    public function invalidAlternative(): void {}

    #[AllOf]
    public function emptyAll(): void {}

    #[OneOf]
    public function emptyOne(): void {}

    public function missing(): void {}

    #[Allow]
    #[Allow]
    public function duplicate(): void {}
}

/** A factory double used only at the DI boundary. */
final class LifecycleAttributeFactory implements FactoryInterface
{
    public array $calls = [];
    public ?object $result = null;
    public ?RuntimeException $failure = null;

    public function make(string $entry, array $params = []): object
    {
        $this->calls[] = [$entry, $params];
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->result ?? new $entry(...$params);
    }
}

it('creates fresh policies at each attribute resolution without resetting an already resolved policy', function (bool $reference): void {
    $provider = new AttributePolicyProvider(new FakeFactory());
    $action = LifecycleDirectAction::class . ($reference ? '::referenced' : '');
    $actor = new stdClass();
    $context = new Context(['operation' => 'publish']);
    $first = $provider->provideFor($action);
    expect($first)->toBeInstanceOf(PolicyInterface::class);
    expect($first->enforce($actor, $context))->toBeTrue()
        ->and($first->enforce($actor, $context))->toBeInstanceOf(DenyReason::class);
    $second = $provider->provideFor($action);
    expect($second)->toBeInstanceOf(PolicyInterface::class)
        ->and($second === $first)->toBeFalse()
        ->and($second->enforce($actor, $context))->toBeTrue();
    $enforcer = new PolicyEnforcer($provider);
    expect($enforcer->can($action, $actor, ['operation' => 'read']))->toBeFalse()
        ->and($enforcer->can($action, $actor, ['operation' => 'publish']))->toBeTrue()
        ->and($enforcer->can($action, $actor, ['operation' => 'publish']))->toBeTrue();
})->with([false, true]);

it('preserves an explicitly shared policy returned by the application DI factory', function (): void {
    $factory = new LifecycleAttributeFactory();
    $shared = new LifecycleStatefulAttribute('publish');
    $factory->result = $shared;
    $provider = new AttributePolicyProvider($factory);
    $action = LifecycleDirectAction::class . '::referenced';
    $actor = new stdClass();
    $context = new Context(['operation' => 'publish']);
    $first = $provider->provideFor($action);
    $second = $provider->provideFor($action);

    expect($first)->toBe($shared)->and($second)->toBe($shared)
        ->and($first->enforce($actor, $context))->toBeTrue()
        ->and($second->enforce($actor, $context))->toBeInstanceOf(DenyReason::class)
        ->and($factory->calls)->toBe(array_fill(0, 2, [LifecycleStatefulAttribute::class, ['operation' => 'publish']]));
});

it('uses custom policy reference attributes in repeated AND declarations and mixed OR composites', function (bool $read, bool $write, bool $andAllowed, bool $orAllowed): void {
    $factory = new LifecycleAttributeFactory();
    $enforcer = new PolicyEnforcer(new AttributePolicyProvider($factory));
    $actor = new stdClass();
    $context = ['read' => $read, 'write' => $write];
    $action = LifecycleCompositeActions::class;

    expect($enforcer->can($action . '::required', $actor, $context))->toBe($andAllowed)
        ->and($enforcer->can($action . '::alternative', $actor, $context))->toBe($orAllowed)
        ->and($factory->calls)->toBe([
            [LifecycleOperationPolicy::class, ['operation' => 'read']],
            [LifecycleOperationPolicy::class, ['operation' => 'write']],
            [LifecycleOperationPolicy::class, ['operation' => 'read']],
        ]);
})->with([
    [false, false, false, false], [true, false, false, true],
    [false, true, false, true], [true, true, true, true],
]);

it('distinguishes explicit empty attribute compositions from an unmapped action', function (MissingPolicyBehavior $behavior, bool $missingAllowed): void {
    $provider = new AttributePolicyProvider(new FakeFactory());
    $enforcer = new PolicyEnforcer($provider, behavior: $behavior);
    $class = LifecycleCompositeActions::class;
    $actor = new stdClass();
    $and = $provider->provideFor($class . '::emptyAll');
    $or = $provider->provideFor($class . '::emptyOne');

    expect($and)->toBeInstanceOf(PolicyInterface::class)
        ->and($or)->toBeInstanceOf(PolicyInterface::class)
        ->and($provider->provideFor($class . '::missing'))->toBeNull()
        ->and($enforcer->can($class . '::emptyAll', $actor))->toBeTrue()
        ->and($enforcer->can($class . '::emptyOne', $actor))->toBeFalse()
        ->and($enforcer->can($class . '::missing', $actor))->toBe($missingAllowed);
    $denied = $enforcer->check($class . '::emptyOne', $actor);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->policyClass)->toBe(\Componenta\Policy\Policies\OneOf::class);
})->with([[MissingPolicyBehavior::DENY, false], [MissingPolicyBehavior::ALLOW, true]]);

it('does not skip construction failures inside OR even if another alternative would allow', function (bool $invalidResult): void {
    $factory = new LifecycleAttributeFactory();
    $failure = new RuntimeException('external construction failure');
    if ($invalidResult) {
        $factory->result = new stdClass();
    } else {
        $factory->failure = $failure;
    }
    $enforcer = new PolicyEnforcer(new AttributePolicyProvider($factory), behavior: MissingPolicyBehavior::ALLOW);
    $action = LifecycleCompositeActions::class . '::invalidAlternative';
    if ($invalidResult) {
        expect(fn () => $enforcer->can($action, new stdClass()))->toThrow(InvalidPolicyFactoryResultException::class);
    } else {
        try {
            $enforcer->can($action, new stdClass());
            test()->fail('A construction failure must not become a successful alternative.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
    }
    $factory->result = null;
    $factory->failure = null;
    expect($enforcer->can($action, new stdClass()))->toBeTrue()
        ->and($factory->calls)->toBe(array_fill(0, 2, [LifecycleOperationPolicy::class, ['operation' => 'write']]));
})->with([false, true]);

it('propagates native attribute declaration errors but does not instantiate shadowed declarations', function (): void {
    $action = LifecycleCompositeActions::class . '::duplicate';
    $attributes = new AttributePolicyProvider(new FakeFactory());
    $enforcer = new PolicyEnforcer($attributes, behavior: MissingPolicyBehavior::ALLOW);
    expect(fn () => $enforcer->can($action, new stdClass()))->toThrow(Error::class);

    $mapped = new ArrayPolicyProvider(new FakeContainer(), [$action => new Deny('explicit map denial')]);
    $enforcer = new PolicyEnforcer(new CompositePolicyProvider([$mapped, $attributes]), behavior: MissingPolicyBehavior::ALLOW);
    $denied = $enforcer->check($action, new stdClass());
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->value)->toBe('explicit map denial');
});
