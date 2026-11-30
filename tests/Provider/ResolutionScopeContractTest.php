<?php

declare(strict_types=1);

use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Exception\PolicyProviderCapacityException;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Provider\AllOfPolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Provider\OneOfPolicyProvider;

/** A controllable collaborator at the custom provider boundary. */
final readonly class ScopeContractDelegate implements PolicyProviderInterface
{
    public function __construct(private Closure $resolve) {}

    public function provideFor(string $actionId): ?PolicyInterface
    {
        return ($this->resolve)($actionId);
    }
}

it('releases a failed nested entry without forgetting the still active outer entry', function (string $chainClass): void {
    $failure = new RuntimeException('optional lookup unavailable');
    $policy = new Allow();
    $attempts = 0;
    $inner = new $chainClass([new ScopeContractDelegate(static function () use (&$attempts, $failure, $policy): PolicyInterface {
        if (++$attempts === 1) {
            throw $failure;
        }

        return $policy;
    })]);
    $outer = null;
    $outerCalls = 0;
    $outer = new $chainClass([new ScopeContractDelegate(static function (string $action) use ($inner, $policy, $failure, &$outer, &$outerCalls): ?PolicyInterface {
        // Bound erroneous recursive re-entry to keep a regression from exhausting the stack.
        if (++$outerCalls !== 1) {
            return null;
        }
        try {
            $inner->provideFor($action);
            test()->fail('Expected failure from the nested provider.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
        expect(fn () => $outer->provideFor($action))->toThrow(InvalidPolicyConfigurationException::class);
        expect($inner->provideFor($action))->toBe($policy);

        return $policy;
    })]);

    expect($outer->provideFor('edit'))->toBe($policy)
        ->and($attempts)->toBe(2)
        ->and($outerCalls)->toBe(1)
        ->and($inner->provideFor('edit'))->toBe($policy);
})->with([CompositePolicyProvider::class, AllOfPolicyProvider::class, OneOfPolicyProvider::class]);

it('counts work performed by a failed nested lookup against the same resolution budget', function (int $requested, bool $allowed): void {
    $failure = new RuntimeException('optional lookup unavailable');
    $policy = new Allow();
    $failed = new CompositePolicyProvider([new ScopeContractDelegate(static fn () => throw $failure)]);
    $empty = new AllOfPolicyProvider();
    $completed = 0;
    $outer = new OneOfPolicyProvider([new ScopeContractDelegate(static function () use ($failed, $empty, $failure, $requested, $policy, &$completed): PolicyInterface {
        try {
            $failed->provideFor('optional');
            test()->fail('Expected the original lookup failure.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
        for ($i = 0; $i < $requested; ++$i) {
            $empty->provideFor('optional');
            ++$completed;
        }

        return $policy;
    })]);

    // One outer provider visit, one public re-entry and one failed inner visit
    // leave 9,997 visits. An exception must not refund consumed work.
    if ($allowed) {
        expect($outer->provideFor('edit'))->toBe($policy);
    } else {
        expect(fn () => $outer->provideFor('edit'))->toThrow(PolicyProviderCapacityException::class, 'visits');
    }
    expect($completed)->toBe(9997)
        ->and($empty->provideFor('optional'))->toBeNull();
})->with([[9997, true], [9998, false]]);

it('keeps visit budgets independent at the exact limit across fibers and the main execution', function (bool $cancelFirst): void {
    $policy = new Allow();
    $misses = 0;
    $lastVisits = 0;
    $miss = new ScopeContractDelegate(static function () use (&$misses): null {
        ++$misses;

        return null;
    });
    $pause = new ScopeContractDelegate(static function (string $action): null {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend($action);
        }

        return null;
    });
    $last = new ScopeContractDelegate(static function () use ($policy, &$lastVisits): PolicyInterface {
        ++$lastVisits;

        return $policy;
    });
    $chain = new CompositePolicyProvider([...array_fill(0, 9998, $miss), $pause, $last]);
    $first = new Fiber(static fn () => $chain->provideFor('edit'));
    $second = new Fiber(static fn () => $chain->provideFor('edit'));
    expect($first->start())->toBe('edit')
        ->and($second->start())->toBe('edit')
        ->and($misses)->toBe(19996)
        ->and($lastVisits)->toBe(0);
    expect($chain->provideFor('edit'))->toBe($policy)
        ->and($misses)->toBe(29994)
        ->and($lastVisits)->toBe(1);

    if ($cancelFirst) {
        $failure = new RuntimeException('resolution cancelled');
        try {
            $first->throw($failure);
            test()->fail('Expected the injected cancellation to propagate.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
    } else {
        $first->resume();
        expect($first->getReturn())->toBe($policy);
    }
    $second->resume();
    expect($second->getReturn())->toBe($policy)
        ->and($misses)->toBe(29994)
        ->and($lastVisits)->toBe($cancelFirst ? 2 : 3);

    expect($chain->provideFor('edit'))->toBe($policy)
        ->and($misses)->toBe(39992)
        ->and($lastVisits)->toBe($cancelFirst ? 3 : 4);
})->with([false, true]);
