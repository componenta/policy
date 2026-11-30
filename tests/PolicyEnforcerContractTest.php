<?php

declare(strict_types=1);

use Componenta\Policy\Context\Context;
use Componenta\Policy\Context\ContextFactoryInterface;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\AccessDenied;
use Componenta\Policy\Exception\AccessDeniedException;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidActionIdException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\CallbackPolicy;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;

final class EnforcerContractContextFactory implements ContextFactoryInterface
{
    public array $calls = [];
    public ?ContextInterface $lastContext = null;

    public function __construct(private readonly string $stamp) {}

    public function create(string $actionId, array $attributes = []): ContextInterface
    {
        $this->calls[] = [$actionId, $attributes];

        return $this->lastContext = new Context(array_replace($attributes, ['stamp' => $this->stamp]));
    }
}

it('forwards the same actor and resolved context once and preserves explicit denial in every enforcer flow', function (string $method, bool $asObject): void {
    $actor = new stdClass();
    $attributes = ['stamp' => 'caller', 'resource' => new stdClass()];
    $context = new Context($attributes);
    $factory = new EnforcerContractContextFactory('trusted');
    $reason = new DenyReason('resource locked', 'ApplicationPolicy');
    $calls = [];
    $container = new FakeContainer();
    $policy = new CallbackPolicy(static function (object $subject, ContextInterface $current) use ($reason, &$calls): DenyReason {
        $calls[] = ['evaluate', $subject, $current];

        return $reason;
    });
    $provider = new ArrayPolicyProvider($container, ['edit' => static function ($services) use ($policy, &$calls): PolicyInterface {
        $calls[] = ['resolve', $services];

        return $policy;
    }]);
    $enforcer = new PolicyEnforcer($provider, $factory, MissingPolicyBehavior::ALLOW);
    $input = $asObject ? $context : $attributes;

    if ($method === 'enforce') {
        try {
            $enforcer->enforce('edit', $actor, $input);
            test()->fail('An explicit denial must not be overridden by ALLOW fallback.');
        } catch (AccessDeniedException $exception) {
            expect($exception->getCode())->toBe(403);
            $result = $exception->denied;
        }
    } else {
        $result = $enforcer->{$method}('edit', $actor, $input);
    }

    $resolved = $asObject ? $context : $factory->lastContext;
    expect($resolved)->toBeInstanceOf(ContextInterface::class)
        ->and($resolved->getAttribute('stamp'))->toBe($asObject ? 'caller' : 'trusted')
        ->and($resolved->getAttribute('resource'))->toBe($attributes['resource'])
        ->and($factory->calls)->toBe($asObject ? [] : [['edit', $attributes]])
        ->and($calls)->toBe([['resolve', $container], ['evaluate', $actor, $resolved]]);

    if ($method === 'can') {
        expect($result)->toBeFalse();
    } else {
        expect($result)->toBeInstanceOf(AccessDenied::class)
            ->and($result->actionId)->toBe('edit')
            ->and($result->actor)->toBe($actor)
            ->and($result->context)->toBe($resolved)
            ->and($result->reason)->toBe($reason);
    }
})->with([
    'check array' => ['check', false],
    'check context' => ['check', true],
    'can array' => ['can', false],
    'can context' => ['can', true],
    'enforce array' => ['enforce', false],
    'enforce context' => ['enforce', true],
]);

it('preserves the original failure and never falls through after context or provider resolution fails', function (string $method, string $phase): void {
    $failure = new RuntimeException('external service failed');
    $trace = [];
    $factory = new class($phase, $failure, $trace) implements ContextFactoryInterface {
        public function __construct(private string $phase, private RuntimeException $failure, private array &$trace) {}
        public function create(string $actionId, array $attributes = []): ContextInterface
        {
            $this->trace[] = 'context';
            if ($this->phase === 'context') {
                throw $this->failure;
            }

            return new Context($attributes);
        }
    };
    $container = new FakeContainer();
    $broken = new ArrayPolicyProvider($container, ['edit' => static function () use ($failure, &$trace): never {
        $trace[] = 'provider';
        throw $failure;
    }]);
    $fallback = new ArrayPolicyProvider($container, ['edit' => static function () use (&$trace): PolicyInterface {
        $trace[] = 'fallback';

        return new CallbackPolicy(static fn (): true => true);
    }]);
    $enforcer = new PolicyEnforcer(new CompositePolicyProvider([$broken, $fallback]), $factory, MissingPolicyBehavior::ALLOW);

    try {
        $enforcer->{$method}('edit', new stdClass(), ['request' => 'current']);
        test()->fail('An evaluation error is not an authorization decision.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure);
    }
    expect($trace)->toBe($phase === 'context' ? ['context'] : ['context', 'provider']);
})->with([
    ['check', 'context'], ['can', 'context'], ['enforce', 'context'],
    ['check', 'provider'], ['can', 'provider'], ['enforce', 'provider'],
]);

it('validates action identifiers before context construction or provider resolution in every flow', function (string $method): void {
    $factory = new EnforcerContractContextFactory('trusted');
    $enforcer = new PolicyEnforcer(new ArrayPolicyProvider(new FakeContainer()), $factory, MissingPolicyBehavior::ALLOW);

    expect(fn () => $enforcer->{$method}('0', new stdClass(), []))->toThrow(InvalidActionIdException::class)
        ->and($factory->calls)->toBe([]);
})->with(['check', 'can', 'enforce']);

it('changes only the selected enforcer dependency and keeps the original configuration usable', function (): void {
    $factory = new EnforcerContractContextFactory('original');
    $container = new FakeContainer();
    $stampPolicy = new CallbackPolicy(static fn (object $actor, ContextInterface $context): true|DenyReason =>
        $context->getAttribute('stamp') === $context->getAttribute('expected')
            ? true : new DenyReason('incorrect factory')
    );
    $provider = new ArrayPolicyProvider($container, ['stamp' => $stampPolicy, 'edit' => new Deny('protected')]);
    $base = new PolicyEnforcer($provider, $factory, MissingPolicyBehavior::ALLOW);
    $actor = new stdClass();
    $replacement = new ArrayPolicyProvider($container, ['edit' => $stampPolicy]);
    $swapped = $base->withProvider($replacement);
    $newFactory = $base->withFactory(new EnforcerContractContextFactory('replacement'));
    $strict = $base->withBehavior(MissingPolicyBehavior::DENY);

    expect($swapped->can('edit', $actor, ['expected' => 'original']))->toBeTrue()
        ->and($swapped->can('edit', $actor, ['expected' => 'different']))->toBeFalse()
        ->and($swapped->can('missing', $actor))->toBeTrue()
        ->and($newFactory->can('stamp', $actor, ['expected' => 'replacement']))->toBeTrue()
        ->and($newFactory->can('edit', $actor))->toBeFalse()
        ->and($newFactory->can('missing', $actor))->toBeTrue()
        ->and($strict->can('stamp', $actor, ['expected' => 'original']))->toBeTrue()
        ->and($strict->can('missing', $actor))->toBeFalse()
        ->and($base->can('edit', $actor))->toBeFalse()
        ->and($base->can('stamp', $actor, ['expected' => 'original']))->toBeTrue()
        ->and($base->can('missing', $actor))->toBeTrue();
});
