<?php

declare(strict_types=1);

use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Exception\PolicyProviderCapacityException;
use Componenta\Policy\Provider\AllOfPolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Provider\OneOfPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeProvider;
use Componenta\Policy\Tests\Fixture\RecordingPolicy;

it('rejects non-provider registrations during construction even when they expose the expected method', function (string $class): void {
    $invalid = new class {
        public function provideFor(string $actionId): ?PolicyInterface
        {
            return RecordingPolicy::allow();
        }
    };

    expect(fn () => new $class([$invalid]))->toThrow(TypeError::class)
        ->and(fn () => new $class([null]))->toThrow(TypeError::class)
        ->and(fn () => new $class([new FakeProvider(), $invalid]))->toThrow(TypeError::class);
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);

it('preserves provider order and identity for keyed registration arrays', function (string $class): void {
    $policy = RecordingPolicy::deny();
    $first = new FakeProvider();
    $second = new FakeProvider(['x' => $policy]);
    $provider = new $class(['first' => $first, 42 => $second]);

    expect($provider->provideFor('x'))->toBe($policy)
        ->and($first->calls['x'] ?? 0)->toBe(1)
        ->and($second->calls['x'] ?? 0)->toBe(1);
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);

it('rejects direct and indirect cycles without mutating the configured chain', function (string $class): void {
    $policy = RecordingPolicy::deny();
    $provider = new $class([new FakeProvider(['x' => $policy])]);

    foreach (['add', 'prepend'] as $method) {
        expect(fn () => $provider->$method($provider))
            ->toThrow(InvalidArgumentException::class, 'Circular policy provider registration.');

        foreach ([CompositePolicyProvider::class, AllOfPolicyProvider::class, OneOfPolicyProvider::class] as $otherClass) {
            $other = new $otherClass([$provider]);

            expect(fn () => $provider->$method($other))
                ->toThrow(InvalidArgumentException::class, 'Circular policy provider registration.')
                ->and($provider->provideFor('x'))->toBe($policy)
                ->and($other->provideFor('x'))->toBe($policy);
        }
    }

    $middle = new AllOfPolicyProvider([$provider]);
    $outer = new OneOfPolicyProvider([$middle]);

    expect(fn () => $provider->prepend($outer))
        ->toThrow(InvalidArgumentException::class)
        ->and($provider->provideFor('missing'))->toBeNull()
        ->and($outer->provideFor('x'))->toBe($policy);
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);

it('allows shared acyclic subchains and preserves duplicate registration semantics', function (string $class): void {
    $leaf = new FakeProvider();
    $shared = new $class([$leaf]);
    $provider = new $class([new $class([$shared]), new $class([$shared])]);

    expect($provider->provideFor('missing'))->toBeNull()
        ->and($leaf->calls['missing'] ?? 0)->toBe(2);

    $duplicates = new $class([$leaf, $leaf]);

    expect($duplicates->provideFor('duplicate'))->toBeNull()
        ->and($leaf->calls['duplicate'] ?? 0)->toBe(2);

    $clone = clone $shared;
    $shared->add($clone);

    expect($shared->provideFor('clone'))->toBeNull()
        ->and($leaf->calls['clone'] ?? 0)->toBe(2);
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);


it('bounds exponentially repeated acyclic provider subchains without caching or falling through', function (string $class): void {
    $leaf = new FakeProvider();
    $chain = new $class([$leaf]);
    for ($i = 0; $i < 14; ++$i) {
        $chain = new $class([$chain, $chain]);
    }

    $enforcer = new \Componenta\Policy\PolicyEnforcer(
        $chain,
        behavior: \Componenta\Policy\MissingPolicyBehavior::ALLOW,
    );

    expect(fn () => $enforcer->can('missing', new stdClass()))
        ->toThrow(\Componenta\Policy\Exception\PolicyProviderCapacityException::class, 'visits')
        ->and($leaf->calls['missing'])->toBeGreaterThan(0)
        ->and($leaf->calls['missing'])->toBeLessThan(10_000);
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);

it('accepts the exact visit limit and gives every invocation a new budget', function (): void {
    $leaf = new FakeProvider();
    $chain = new CompositePolicyProvider(array_fill(0, 10_000, $leaf));

    expect($chain->provideFor('first'))->toBeNull()
        ->and($leaf->calls['first'])->toBe(10_000)
        ->and($chain->provideFor('second'))->toBeNull()
        ->and($leaf->calls['second'])->toBe(10_000);

    $chain->add($leaf);
    expect(fn () => $chain->provideFor('over'))
        ->toThrow(\Componenta\Policy\Exception\PolicyProviderCapacityException::class, 'visits')
        ->and($leaf->calls['over'])->toBe(10_000);
});

it('counts a nested chain exactly once at the provider visit limit', function (): void {
    $leaf = new FakeProvider();
    $inner = new CompositePolicyProvider(array_fill(0, 9_999, $leaf));
    $outer = new CompositePolicyProvider([$inner]);

    expect($outer->provideFor('at-limit'))->toBeNull()
        ->and($leaf->calls['at-limit'])->toBe(9_999);

    $inner->add($leaf);
    expect(fn () => $outer->provideFor('over-limit'))->toThrow(PolicyProviderCapacityException::class, 'visits')
        ->and($leaf->calls['over-limit'])->toBe(9_999);
});

it('bounds nesting while accepting the exact supported chain depth', function (): void {
    $leaf = new FakeProvider();
    $chain = new CompositePolicyProvider([$leaf]);
    for ($i = 1; $i < 128; ++$i) {
        $chain = new CompositePolicyProvider([$chain]);
    }

    expect($chain->provideFor('at-limit'))->toBeNull()
        ->and($leaf->calls['at-limit'])->toBe(1);

    $outer = new CompositePolicyProvider([$chain]);
    expect(fn () => $outer->provideFor('over-limit'))
        ->toThrow(\Componenta\Policy\Exception\PolicyProviderCapacityException::class, 'nesting')
        ->and(isset($leaf->calls['over-limit']))->toBeFalse();
});

it('keeps short-circuit behavior for large registrations when the first provider resolves', function (): void {
    $allowed = RecordingPolicy::allow();
    $leaf = new FakeProvider();
    $chain = new CompositePolicyProvider([
        new FakeProvider(['action' => $allowed]),
        ...array_fill(0, 10_001, $leaf),
    ]);

    expect($chain->provideFor('action'))->toBe($allowed)
        ->and($leaf->calls)->toBe([]);
});


final class ReentrantPolicyProvider implements PolicyProviderInterface
{
    /** @var Closure(string): (?PolicyInterface)|null */
    public ?Closure $delegate = null;
    public int $calls = 0;

    public function provideFor(string $actionId): ?PolicyInterface
    {
        ++$this->calls;

        return $this->delegate === null ? null : ($this->delegate)($actionId);
    }
}

it('rejects a repeated public chain and action during custom provider delegation', function (string $class): void {
    $delegate = new ReentrantPolicyProvider();
    $chain = new $class([$delegate]);
    // Bound the old behavior so a regression fails the test instead of overflowing the stack.
    $delegate->delegate = static fn (string $actionId): ?PolicyInterface =>
        $delegate->calls < 8 ? $chain->provideFor($actionId) : null;

    expect(fn () => $chain->provideFor('read'))
        ->toThrow(InvalidPolicyConfigurationException::class, 'Recursive policy provider resolution')
        ->and($delegate->calls)->toBe(1);

    $delegate->delegate = null;
    expect($chain->provideFor('read'))->toBeNull();
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);

it('rejects indirect recursive delegation but permits the same action on different chains', function (): void {
    $left = new ReentrantPolicyProvider();
    $right = new ReentrantPolicyProvider();
    $first = new CompositePolicyProvider([$left]);
    $second = new OneOfPolicyProvider([$right]);
    $left->delegate = static fn (string $actionId): ?PolicyInterface =>
        $left->calls < 8 ? $second->provideFor($actionId) : null;
    $right->delegate = static fn (string $actionId): ?PolicyInterface => $first->provideFor($actionId);

    expect(fn () => $first->provideFor('read'))->toThrow(InvalidPolicyConfigurationException::class)
        ->and($left->calls)->toBe(1)
        ->and($right->calls)->toBe(1);

    $policy = RecordingPolicy::allow();
    $right->delegate = static fn (): PolicyInterface => $policy;
    expect($first->provideFor('read'))->toBe($policy);
});

it('bounds nested public resolutions with distinct actions while preserving valid nested lookups', function (): void {
    $delegate = new ReentrantPolicyProvider();
    $chain = new AllOfPolicyProvider([$delegate]);
    $policy = RecordingPolicy::allow();
    $delegate->delegate = static fn (string $actionId): ?PolicyInterface =>
        $actionId === 'outer' ? $chain->provideFor('inner') : $policy;

    expect($chain->provideFor('outer'))->toBe($policy);

    $delegate->delegate = static function (string $actionId) use ($chain, $policy): ?PolicyInterface {
        $depth = (int) substr($actionId, 7);

        return $depth < 128 ? $chain->provideFor('nested.' . ($depth + 1)) : $policy;
    };
    expect($chain->provideFor('nested.1'))->toBe($policy);

    $delegate->delegate = static function (string $actionId) use ($chain): ?PolicyInterface {
        $depth = (int) substr($actionId, 7);

        return $depth < 129 ? $chain->provideFor('nested.' . ($depth + 1)) : null;
    };
    expect(fn () => $chain->provideFor('nested.1'))
        ->toThrow(PolicyProviderCapacityException::class, 'nesting');

    $delegate->delegate = null;
    expect($chain->provideFor('nested.1'))->toBeNull();
});

it('isolates active resolution state across fibers and the main execution', function (): void {
    $delegate = new ReentrantPolicyProvider();
    $chain = new CompositePolicyProvider([$delegate]);
    $policy = RecordingPolicy::allow();
    $delegate->delegate = static function (string $actionId) use ($policy): PolicyInterface {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend($actionId);
        }

        return $policy;
    };

    $first = new Fiber(static fn () => $chain->provideFor('read'));
    $second = new Fiber(static fn () => $chain->provideFor('read'));
    expect($first->start())->toBe('read')
        ->and($second->start())->toBe('read')
        ->and($chain->provideFor('read'))->toBe($policy);
    $second->resume();
    $first->resume();
    expect($first->getReturn())->toBe($policy)
        ->and($second->getReturn())->toBe($policy);
});

it('does not retain an abandoned suspended fiber or poison subsequent resolutions', function (): void {
    $delegate = new ReentrantPolicyProvider();
    $chain = new CompositePolicyProvider([$delegate]);
    $policy = RecordingPolicy::allow();
    $delegate->delegate = static function () use ($policy): PolicyInterface {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }

        return $policy;
    };

    $fiber = new Fiber(static fn () => $chain->provideFor('read'));
    $fiber->start();
    $weak = WeakReference::create($fiber);
    unset($fiber);
    gc_collect_cycles();

    expect($weak->get())->toBeNull()
        ->and($chain->provideFor('read'))->toBe($policy);

    $failure = new LogicException('Provider failure');
    $delegate->delegate = static fn () => throw $failure;
    try {
        $chain->provideFor('read');
        test()->fail('Expected provider failure.');
    } catch (LogicException $exception) {
        expect($exception)->toBe($failure);
    }
    $delegate->delegate = null;
    expect($chain->provideFor('read'))->toBeNull();
});


it('marks directly traversed chains active before custom providers can re-enter them', function (string $outerClass, string $innerClass): void {
    $delegate = new ReentrantPolicyProvider();
    $inner = new $innerClass([$delegate]);
    $outer = new $outerClass([$inner]);
    $delegate->delegate = static fn (string $actionId): ?PolicyInterface =>
        $delegate->calls < 4 ? $inner->provideFor($actionId) : null;

    expect(fn () => $outer->provideFor('read'))
        ->toThrow(InvalidPolicyConfigurationException::class, 'Recursive policy provider resolution')
        ->and($delegate->calls)->toBe(1);

    $delegate->delegate = null;
    expect($outer->provideFor('read'))->toBeNull();
})->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
])->with([
    CompositePolicyProvider::class,
    AllOfPolicyProvider::class,
    OneOfPolicyProvider::class,
]);

it('counts direct traversal and public re-entry in the same nesting limit', function (int $innerDepth): void {
    $leaf = new FakeProvider();
    $inner = new AllOfPolicyProvider([$leaf]);
    for ($i = 1; $i < $innerDepth; ++$i) {
        $inner = new AllOfPolicyProvider([$inner]);
    }

    $delegate = new ReentrantPolicyProvider();
    $delegate->delegate = static fn (string $actionId): ?PolicyInterface => $inner->provideFor($actionId);
    $outer = new OneOfPolicyProvider([$delegate]);
    for ($i = 1; $i < 64; ++$i) {
        $outer = new CompositePolicyProvider([$outer]);
    }

    if ($innerDepth === 64) {
        expect($outer->provideFor('read'))->toBeNull()
            ->and($leaf->calls)->toBe(['read' => 1]);
    } else {
        expect(fn () => $outer->provideFor('read'))
            ->toThrow(PolicyProviderCapacityException::class, 'nesting')
            ->and($leaf->calls)->toBe([]);
    }
})->with([64, 65]);

it('shares the visit budget across sequential public delegation and resets it at the next root', function (): void {
    $leaf = new FakeProvider();
    $inner = new AllOfPolicyProvider(array_fill(0, 1000, $leaf));
    $delegate = new ReentrantPolicyProvider();
    $delegate->delegate = static function () use ($inner): ?PolicyInterface {
        for ($i = 0; $i < 11; ++$i) {
            $inner->provideFor('nested');
        }

        return null;
    };

    $outer = new CompositePolicyProvider([$delegate]);
    expect(fn () => $outer->provideFor('read'))
        ->toThrow(PolicyProviderCapacityException::class, 'visits')
        ->and($leaf->calls)->toBe(['nested' => 9989])
        ->and($inner->provideFor('next'))->toBeNull()
        ->and($leaf->calls)->toBe(['nested' => 9989, 'next' => 1000]);
});

it('charges even empty public sub-resolutions to the shared budget', function (): void {
    $inner = new OneOfPolicyProvider();
    $delegate = new ReentrantPolicyProvider();
    $completed = 0;
    $delegate->delegate = static function () use ($inner, &$completed): ?PolicyInterface {
        for ($i = 0; $i < 10_000; ++$i) {
            $inner->provideFor('nested');
            ++$completed;
        }

        return null;
    };

    expect(fn () => (new CompositePolicyProvider([$delegate]))->provideFor('read'))
        ->toThrow(PolicyProviderCapacityException::class, 'visits')
        ->and($completed)->toBe(9999);
});

it('allows a decisive nested match on the exact shared visit limit', function (): void {
    $leaf = new FakeProvider();
    $policy = RecordingPolicy::allow();
    $unvisited = new FakeProvider();
    $inner = new CompositePolicyProvider([
        ...array_fill(0, 9997, $leaf),
        new FakeProvider(['read' => $policy]),
        $unvisited,
    ]);
    $delegate = new ReentrantPolicyProvider();
    $delegate->delegate = static fn (string $actionId): ?PolicyInterface => $inner->provideFor($actionId);

    expect((new CompositePolicyProvider([$delegate]))->provideFor('read'))->toBe($policy)
        ->and($leaf->calls)->toBe(['read' => 9997])
        ->and($unvisited->calls)->toBe([]);
});


it('keeps different active actions independent and preserves the outer entry after nested cleanup', function (): void {
    $delegate = new ReentrantPolicyProvider();
    $chain = new CompositePolicyProvider([$delegate]);
    $policy = RecordingPolicy::allow();
    $delegate->delegate = static function (string $actionId) use ($chain, $policy): ?PolicyInterface {
        if ($actionId === 'outer') {
            expect($chain->provideFor('inner'))->toBe($policy);
            expect(fn () => $chain->provideFor('outer'))->toThrow(InvalidPolicyConfigurationException::class);

            return $policy;
        }

        expect(fn () => $chain->provideFor('outer'))->toThrow(InvalidPolicyConfigurationException::class);

        return $policy;
    };

    expect($chain->provideFor('outer'))->toBe($policy)
        ->and($delegate->calls)->toBe(2);

    $delegate->delegate = static fn (): PolicyInterface => $policy;
    expect($chain->provideFor('outer'))->toBe($policy)
        ->and($chain->provideFor('inner'))->toBe($policy);
});
