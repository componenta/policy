<?php

declare(strict_types=1);

use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyFactoryResultException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\CallbackPolicy;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\AllOfPolicyProvider;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Provider\OneOfPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;

it('separates nested provider resolution from policy evaluation and preserves denial provenance', function (
    string $outerClass,
    string $innerClass,
    array $states,
    array $expectedResolution,
    array $expectedEvaluation,
    bool|string|null $expected,
): void {
    $resolution = [];
    $evaluation = [];
    $reasons = [];
    $providers = [];
    $container = new FakeContainer();
    foreach ($states as $name => $state) {
        $reasons[$name] = new DenyReason($name . ' denied', 'ApplicationPolicy');
        $decision = $state === 'allow' ? true : $reasons[$name];
        $providers[] = new ArrayPolicyProvider($container, $state === 'missing' ? [] : [
            'edit' => static function () use ($name, $decision, &$resolution, &$evaluation): PolicyInterface {
                $resolution[] = $name;

                return new CallbackPolicy(static function () use ($name, $decision, &$evaluation): true|DenyReason {
                    $evaluation[] = $name;

                    return $decision;
                });
            },
        ]);
    }
    $root = new $outerClass([new $innerClass([$providers[0], $providers[1]]), $providers[2]]);
    $policy = $root->provideFor('edit');

    expect($resolution)->toBe($expectedResolution)->and($evaluation)->toBe([]);
    if ($expected === null) {
        expect($policy)->toBeNull();
        return;
    }

    expect($policy)->toBeInstanceOf(PolicyInterface::class);
    $decision = $policy->enforce(new stdClass(), new Context());
    expect($decision)->toBe($expected === true ? true : $reasons[$expected])
        ->and($evaluation)->toBe($expectedEvaluation);
})->with([
    'first match is a denial, not a miss' => [
        CompositePolicyProvider::class, AllOfPolicyProvider::class,
        ['a' => 'deny', 'b' => 'allow', 'c' => 'allow'], ['a', 'b'], ['a'], 'a',
    ],
    'empty AND provider is a miss' => [
        CompositePolicyProvider::class, AllOfPolicyProvider::class,
        ['a' => 'missing', 'b' => 'missing', 'c' => 'deny'], ['c'], ['c'], 'c',
    ],
    'empty OR provider is a miss' => [
        CompositePolicyProvider::class, OneOfPolicyProvider::class,
        ['a' => 'missing', 'b' => 'missing', 'c' => 'deny'], ['c'], ['c'], 'c',
    ],
    'first matching branch may contain OR' => [
        CompositePolicyProvider::class, OneOfPolicyProvider::class,
        ['a' => 'deny', 'b' => 'allow', 'c' => 'deny'], ['a', 'b'], ['a', 'b'], true,
    ],
    'AND resolves all providers but OR short circuits evaluation' => [
        AllOfPolicyProvider::class, OneOfPolicyProvider::class,
        ['a' => 'allow', 'b' => 'deny', 'c' => 'deny'], ['a', 'b', 'c'], ['a', 'c'], 'c',
    ],
    'OR returns the last evaluated denial' => [
        OneOfPolicyProvider::class, CompositePolicyProvider::class,
        ['a' => 'deny', 'b' => 'allow', 'c' => 'deny'], ['a', 'c'], ['a', 'c'], 'c',
    ],
    'OR may allow after a failed AND branch' => [
        OneOfPolicyProvider::class, AllOfPolicyProvider::class,
        ['a' => 'deny', 'b' => 'allow', 'c' => 'allow'], ['a', 'b', 'c'], ['a', 'c'], true,
    ],
    'one matching provider survives nesting' => [
        AllOfPolicyProvider::class, CompositePolicyProvider::class,
        ['a' => 'missing', 'b' => 'allow', 'c' => 'missing'], ['b'], ['b'], true,
    ],
    'all nested providers are missing' => [
        AllOfPolicyProvider::class, OneOfPolicyProvider::class,
        ['a' => 'missing', 'b' => 'missing', 'c' => 'missing'], [], [], null,
    ],
]);

it('does not turn a later factory failure into a missing policy or a successful OR alternative', function (string $class, bool $invalidResult): void {
    $trace = [];
    $failure = new RuntimeException('policy factory failed');
    $container = new FakeContainer();
    $first = new ArrayPolicyProvider($container, ['edit' => static function () use (&$trace): PolicyInterface {
        $trace[] = 'first resolved';

        return new CallbackPolicy(static function () use (&$trace): true {
            $trace[] = 'first evaluated';

            return true;
        });
    }]);
    $broken = new ArrayPolicyProvider($container, ['edit' => static function () use (&$trace, $failure, $invalidResult): mixed {
        $trace[] = 'broken resolved';
        if (!$invalidResult) {
            throw $failure;
        }

        return null;
    }]);
    $last = new ArrayPolicyProvider($container, ['edit' => static function () use (&$trace): PolicyInterface {
        $trace[] = 'last resolved';

        return new CallbackPolicy(static fn (): true => true);
    }]);
    $root = new $class([$first, new CompositePolicyProvider([$broken]), $last]);
    $enforcer = new PolicyEnforcer($root, behavior: MissingPolicyBehavior::ALLOW);

    if ($class === CompositePolicyProvider::class) {
        expect($enforcer->can('edit', new stdClass()))->toBeTrue()
            ->and($trace)->toBe(['first resolved', 'first evaluated']);
        return;
    }

    if ($invalidResult) {
        expect(fn () => $enforcer->can('edit', new stdClass()))->toThrow(InvalidPolicyFactoryResultException::class);
    } else {
        try {
            $enforcer->can('edit', new stdClass());
            test()->fail('The provider failure must propagate before evaluation.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
    }
    expect($trace)->toBe(['first resolved', 'broken resolved']);
})->with([
    [CompositePolicyProvider::class, false], [CompositePolicyProvider::class, true],
    [AllOfPolicyProvider::class, false], [AllOfPolicyProvider::class, true],
    [OneOfPolicyProvider::class, false], [OneOfPolicyProvider::class, true],
]);

it('resolves repeated shared registrations independently before evaluating their distinct results', function (): void {
    $resolutions = 0;
    $evaluations = [];
    $reason = new DenyReason('second resolution denied', 'ApplicationPolicy');
    $leaf = new ArrayPolicyProvider(new FakeContainer(), ['edit' => static function () use (&$resolutions, &$evaluations, $reason): PolicyInterface {
        $current = ++$resolutions;

        return new CallbackPolicy(static function () use ($current, &$evaluations, $reason): true|DenyReason {
            $evaluations[] = $current;

            return $current === 1 ? true : $reason;
        });
    }]);
    $shared = new CompositePolicyProvider([$leaf]);
    $policy = (new AllOfPolicyProvider([$shared, $shared]))->provideFor('edit');

    expect($resolutions)->toBe(2)->and($evaluations)->toBe([]);
    expect($policy)->toBeInstanceOf(PolicyInterface::class)
        ->and($policy->enforce(new stdClass(), new Context()))->toBe($reason)
        ->and($evaluations)->toBe([1, 2]);
});
