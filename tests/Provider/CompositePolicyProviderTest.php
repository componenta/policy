<?php

declare(strict_types=1);

use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeProvider;
use Componenta\Policy\Tests\Fixture\RecordingPolicy;

it('returns the first non-null policy across providers', function () {
    $secondPolicy = RecordingPolicy::allow();

    $composite = new CompositePolicyProvider([
        new FakeProvider(),
        new FakeProvider(['x' => $secondPolicy]),
        new FakeProvider(['x' => RecordingPolicy::deny()]),
    ]);

    expect($composite->provideFor('x'))->toBe($secondPolicy);
});

it('does not query providers after the first match', function () {
    $first = new FakeProvider(['x' => RecordingPolicy::allow()]);
    $second = new FakeProvider(['x' => RecordingPolicy::allow()]);

    $composite = new CompositePolicyProvider([$first, $second]);
    $composite->provideFor('x');

    expect($first->calls['x'] ?? 0)->toBe(1)
        ->and($second->calls['x'] ?? 0)->toBe(0);
});

it('returns null when no provider has a policy for the action', function () {
    $composite = new CompositePolicyProvider([new FakeProvider(), new FakeProvider()]);

    expect($composite->provideFor('x'))->toBeNull();
});

it('prepend() places the new provider at the front of the chain', function () {
    $frontPolicy = RecordingPolicy::deny();
    $backPolicy = RecordingPolicy::allow();

    $composite = new CompositePolicyProvider([new FakeProvider(['x' => $backPolicy])]);
    $composite->prepend(new FakeProvider(['x' => $frontPolicy]));

    // The resolved policy must be the one from the prepended (front) provider.
    expect($composite->provideFor('x'))->toBe($frontPolicy);
});

it('add() places the new provider at the back of the chain', function () {
    $backPolicy = RecordingPolicy::allow();

    // Front provider has no policy for 'x'; composite must fall through to the appended one.
    $composite = new CompositePolicyProvider([new FakeProvider()]);
    $composite->add(new FakeProvider(['x' => $backPolicy]));

    expect($composite->provideFor('x'))->toBe($backPolicy);
});

it('keeps configured provider identities independent of caller references', function (): void {
    $denial = RecordingPolicy::deny();
    $registration = new FakeProvider(['x' => $denial]);
    $provider = new CompositePolicyProvider([&$registration]);

    $registration = new FakeProvider(['x' => RecordingPolicy::allow()]);

    expect($provider->provideFor('x'))->toBe($denial);
});

it('supports an application provider delegating to a separate chain', function (): void {
    $policy = RecordingPolicy::allow();
    $registered = new FakeProvider(['article.read' => $policy]);
    $inner = new CompositePolicyProvider([$registered]);
    $delegate = new class($inner) implements PolicyProviderInterface {
        public function __construct(private readonly PolicyProviderInterface $inner) {}

        public function provideFor(string $actionId): ?PolicyInterface
        {
            return $this->inner->provideFor($actionId);
        }
    };
    $fallback = new FakeProvider();
    $outer = new CompositePolicyProvider([$delegate, $fallback]);

    expect($outer->provideFor('article.read'))->toBe($policy)
        ->and($outer->provideFor('article.list'))->toBeNull()
        ->and($registered->calls)->toBe(['article.read' => 1, 'article.list' => 1])
        ->and($fallback->calls)->toBe(['article.list' => 1]);
});
