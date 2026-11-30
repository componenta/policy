<?php

declare(strict_types=1);

use Componenta\Policy\Context\Context;
use Componenta\Policy\Context\ContextFactory;
use Componenta\Policy\Context\ContextFactoryInterface;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\AccessDeniedException;
use Componenta\Policy\Exception\AccessDenied;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Tests\Fixture\ContextCapturingPolicy;
use Componenta\Policy\Tests\Fixture\FakeActor;
use Componenta\Policy\Tests\Fixture\FakeProvider;
use Componenta\Policy\Tests\Fixture\FakeRole;
use Componenta\Policy\Tests\Fixture\RecordingPolicy;

/**
 * @param array<string, PolicyInterface> $policies
 */
function policyEnforcerForTests(array $policies = [], MissingPolicyBehavior $behavior = MissingPolicyBehavior::DENY): PolicyEnforcer
{
    return new PolicyEnforcer(new FakeProvider($policies), new ContextFactory(), $behavior);
}

function policyTestActor(): FakeActor
{
    return new FakeActor(1, new FakeRole('admin'));
}

describe('check()', function () {
    it('returns true when the resolved policy allows', function () {
        $result = policyEnforcerForTests(['posts.create' => RecordingPolicy::allow()])
            ->check('posts.create', policyTestActor());

        expect($result)->toBeTrue();
    });

    it('returns AccessDenied carrying action, reason, policy class and actor when a policy denies', function () {
        $actor = policyTestActor();

        $result = policyEnforcerForTests(['posts.delete' => RecordingPolicy::deny('not allowed')])
            ->check('posts.delete', $actor);

        expect($result)->toBeInstanceOf(AccessDenied::class)
            ->and($result->actionId)->toBe('posts.delete')
            ->and($result->reason->value)->toBe('not allowed')
            ->and($result->reason->policyClass)->toBe(RecordingPolicy::class)
            ->and($result->actor)->toBe($actor);
    });

    it('passes array-context attributes through the factory to the policy', function () {
        $spy = new ContextCapturingPolicy();

        policyEnforcerForTests(['x' => $spy])->check('x', policyTestActor(), ['foo' => 'bar']);

        expect($spy->lastContext?->getAttribute('foo'))->toBe('bar');
    });
});

describe('missing policy behavior', function () {
    it('denies by default when no policy matches the action', function () {
        $result = policyEnforcerForTests()->check('unmapped', policyTestActor());

        expect($result)->toBeInstanceOf(AccessDenied::class)
            ->and($result->actionId)->toBe('unmapped');
    });

    it('allows when constructed with ALLOW behavior', function () {
        $enforcer = policyEnforcerForTests([], MissingPolicyBehavior::ALLOW);

        expect($enforcer->check('unmapped', policyTestActor()))->toBeTrue();
    });

    it('never derives missing-policy behavior from attributes', function (mixed $value, bool $asObject): void {
        $attributes = ['__MISSING_POLICY_BEHAVIOR' => $value];
        $context = $asObject ? new Context($attributes) : $attributes;
        $actor = policyTestActor();

        $strict = policyEnforcerForTests();
        expect($strict->can('unmapped', $actor, $context))->toBeFalse()
            ->and($strict->check('unmapped', $actor, $context))->toBeInstanceOf(AccessDenied::class)
            ->and(fn () => $strict->enforce('unmapped', $actor, $context))->toThrow(AccessDeniedException::class);

        $permissive = $strict->withBehavior(MissingPolicyBehavior::ALLOW);
        expect($permissive->can('unmapped', $actor, $context))->toBeTrue()
            ->and($permissive->check('unmapped', $actor, $context))->toBeTrue();
        $permissive->enforce('unmapped', $actor, $context);
    })->with([MissingPolicyBehavior::ALLOW, MissingPolicyBehavior::DENY, 'allow', null])
        ->with([false, true]);

    it('treats a formerly special attribute as ordinary policy data', function (bool $asObject): void {
        $spy = new ContextCapturingPolicy();
        $attributes = ['__MISSING_POLICY_BEHAVIOR' => MissingPolicyBehavior::DENY, 'foo' => 'bar'];
        $context = $asObject ? new Context($attributes) : $attributes;
        $enforcer = policyEnforcerForTests(['mapped' => $spy]);

        $enforcer->check('mapped', policyTestActor(), $context);
        expect($spy->lastContext?->toArray())->toBe($attributes);
        if ($asObject) {
            expect($spy->lastContext)->toBe($context);
        }
    })->with([false, true]);

    it('does not take authorization behavior from a custom context factory', function (): void {
        $factory = new class implements ContextFactoryInterface {
            public function create(string $actionId, array $attributes = []): ContextInterface
            {
                return new Context(['__MISSING_POLICY_BEHAVIOR' => MissingPolicyBehavior::ALLOW]);
            }
        };
        $enforcer = new PolicyEnforcer(new FakeProvider(), $factory);

        expect($enforcer->can('unmapped', policyTestActor()))->toBeFalse();
    });
});

describe('enforce()', function () {
    it('does not throw any exception when the policy allows', function () {
        policyEnforcerForTests(['x' => RecordingPolicy::allow()])->enforce('x', policyTestActor());
    })->throwsNoExceptions();

    it('throws AccessDeniedException carrying the denial and HTTP 403 code', function () {
        try {
            policyEnforcerForTests(['x' => RecordingPolicy::deny('nope')])->enforce('x', policyTestActor());
        } catch (AccessDeniedException $e) {
            expect($e->denied->actionId)->toBe('x')
                ->and($e->denied->reason->value)->toBe('nope')
                ->and($e->getCode())->toBe(403);

            return;
        }

        throw new RuntimeException('Expected AccessDeniedException was not thrown');
    });
});

describe('can()', function () {
    it('reduces an allow to true', function () {
        expect(policyEnforcerForTests(['x' => RecordingPolicy::allow()])->can('x', policyTestActor()))->toBeTrue();
    });

    it('reduces a deny to false', function () {
        expect(policyEnforcerForTests(['x' => RecordingPolicy::deny()])->can('x', policyTestActor()))->toBeFalse();
    });
});

describe('immutable configuration', function () {
    it('withProvider returns a new enforcer and leaves the original unchanged', function () {
        $original = policyEnforcerForTests(['x' => RecordingPolicy::allow()]);
        $swapped = $original->withProvider(new FakeProvider(['x' => RecordingPolicy::deny()]));

        expect($original->can('x', policyTestActor()))->toBeTrue()
            ->and($swapped->can('x', policyTestActor()))->toBeFalse();
    });

    it('withBehavior returns a new enforcer and leaves the original unchanged', function () {
        $original = policyEnforcerForTests([], MissingPolicyBehavior::DENY);
        $permissive = $original->withBehavior(MissingPolicyBehavior::ALLOW);

        expect($original->can('unmapped', policyTestActor()))->toBeFalse()
            ->and($permissive->can('unmapped', policyTestActor()))->toBeTrue();
    });

    it('withFactory uses the replacement factory to build contexts for subsequent checks', function () {
        // A custom factory that stamps the actionId into the context - observable via the spy policy.
        $stampingFactory = new class implements ContextFactoryInterface {
            public function create(string $actionId, array $attributes = []): ContextInterface
            {
                return new Context([...$attributes, '__stamped_by_factory' => $actionId]);
            }
        };

        $spy = new ContextCapturingPolicy();
        $enforcer = policyEnforcerForTests(['x' => $spy])->withFactory($stampingFactory);

        $enforcer->check('x', policyTestActor());

        expect($spy->lastContext?->getAttribute('__stamped_by_factory'))->toBe('x');
    });
});

it('does not convert context capacity errors into decisions even with permissive missing-policy behavior', function (): void {
    $payload = array_fill(0, 100_000, 1);
    $enforcer = policyEnforcerForTests([], MissingPolicyBehavior::ALLOW);

    expect(fn () => $enforcer->can('unmapped', policyTestActor(), ['payload' => $payload]))
        ->toThrow(\Componenta\Policy\Exception\ContextCapacityException::class);
});


it('rejects invalid action identifiers before a permissive fallback or provider can allow them', function (string $action): void {
    $provider = new FakeProvider();
    $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);

    expect(fn () => $enforcer->can($action, policyTestActor()))
        ->toThrow(\Componenta\Policy\Exception\InvalidActionIdException::class)
        ->and($provider->calls)->toBe([]);
})->with(['', '0', '42', '-1']);


it('keeps check, can and enforce on the same missing-policy decision path', function (MissingPolicyBehavior $behavior): void {
    $actor = policyTestActor();
    $context = new Context(['request' => 'current']);
    $provider = new FakeProvider();
    $enforcer = new PolicyEnforcer($provider, behavior: $behavior);
    $expected = $behavior === MissingPolicyBehavior::ALLOW;

    expect($enforcer->can('unmapped', $actor, $context))->toBe($expected);
    $checked = $enforcer->check('unmapped', $actor, $context);
    if ($expected) {
        expect($checked)->toBeTrue();
        $enforcer->enforce('unmapped', $actor, $context);
    } else {
        expect($checked)->toBeInstanceOf(AccessDenied::class)
            ->and($checked->actor)->toBe($actor)
            ->and($checked->context)->toBe($context);
        expect(fn () => $enforcer->enforce('unmapped', $actor, $context))
            ->toThrow(AccessDeniedException::class, 'No policy defined');
    }
    expect($provider->calls)->toBe(['unmapped' => 3]);
})->with([MissingPolicyBehavior::DENY, MissingPolicyBehavior::ALLOW]);
