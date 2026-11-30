<?php

declare(strict_types=1);

use Componenta\Policy\Exception\InvalidActionIdException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\Provider\AllOfPolicyProvider;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Provider\OneOfPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeFactory;

it('rejects unrepresentable action IDs at every built-in provider entry even when no policies exist', function (string $action): void {
    $container = new FakeContainer();
    expect(fn () => new ArrayPolicyProvider($container, [$action => new Deny()]))->toThrow(InvalidActionIdException::class);

    foreach ([
        new ArrayPolicyProvider($container),
        new AttributePolicyProvider(new FakeFactory()),
        new CompositePolicyProvider(), new AllOfPolicyProvider(), new OneOfPolicyProvider(),
    ] as $provider) {
        expect(fn () => $provider->provideFor($action))->toThrow(InvalidActionIdException::class);
        $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);
        expect(fn () => $enforcer->can($action, new stdClass()))->toThrow(InvalidActionIdException::class);
    }
})->with(['', '0', '1', '-1', (string) PHP_INT_MIN, (string) PHP_INT_MAX]);

it('preserves distinct valid domain identifiers without numeric coercion or normalization', function (string $action, string $other): void {
    $policy = new Deny('registered policy');
    try {
        $provider = new ArrayPolicyProvider(new FakeContainer(), [$action => $policy]);
        $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);

        expect($provider->provideFor($action))->toBe($policy)
            ->and($provider->provideFor($other))->toBeNull()
            ->and($enforcer->can($action, new stdClass()))->toBeFalse()
            ->and($enforcer->can($other, new stdClass()))->toBeTrue();
    } catch (InvalidActionIdException $exception) {
        test()->fail('A valid domain identifier was rejected: ' . $exception->getMessage());
    }
})->with([
    ['01', '+1'], ['-0', '00'], ['1e2', '1E2'], ['+42', '042'],
    ['posts.Edit', 'posts.edit'], [' read', 'read'],
    [(string) PHP_INT_MAX . '0', (string) PHP_INT_MIN . '0'],
]);
