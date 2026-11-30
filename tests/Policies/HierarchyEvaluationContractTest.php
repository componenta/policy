<?php

declare(strict_types=1);

use Componenta\Policy\Actor\CallbackRoleHierarchy;
use Componenta\Policy\Actor\GraphRoleHierarchy;
use Componenta\Policy\Actor\HierarchicalRoleInterface;
use Componenta\Policy\Actor\RankRoleHierarchy;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleHierarchyInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\ContainsMode;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\CallbackRoleHierarchyException;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Policies\HierarchyPolicy;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeRole;

it('matches a finite-set oracle for native and external hierarchy evaluation independently of role order', function (string $strategy): void {
    $names = ['0', '01', '1', '-0', 'other'];
    // Literal rank and partial-order fixtures. Bit i means superiority over names[i].
    $ranks = [3, 2, 2, 1, 0];
    $rankMasks = [0b11110, 0b11000, 0b11000, 0b10000, 0];
    $graphMasks = [0b01110, 0b01000, 0b01000, 0, 0];
    $hierarchy = match ($strategy) {
        'native' => null,
        'rank' => new RankRoleHierarchy(array_combine($names, $ranks)),
        'graph' => new GraphRoleHierarchy(['0' => ['01', '1'], '01' => ['-0'], '1' => ['-0'], 'other' => []]),
        'callback' => new CallbackRoleHierarchy(static fn (RoleInterface $actor, RoleInterface $target): bool => match ($actor->name) {
            '0' => in_array($target->name, ['01', '1', '-0'], true),
            '01', '1' => $target->name === '-0',
            default => false,
        }),
    };
    $superior = in_array($strategy, ['native', 'rank'], true) ? $rankMasks : $graphMasks;
    $roles = [];
    foreach ($names as $i => $name) {
        // A conflicting native ranking detects accidental fallback in external mode.
        $roles[] = new FakeRole($name, rank: $strategy === 'native' ? $ranks[$i] : -$ranks[$i]);
    }
    $policy = new HierarchyPolicy($hierarchy);
    $sets = [];
    for ($mask = 0; $mask < 32; ++$mask) {
        $set = [];
        foreach ($roles as $i => $role) {
            if (($mask & (1 << $i)) !== 0) {
                $set[] = $role;
            }
        }
        $sets[$mask] = $set;
    }

    foreach ($sets as $actorMask => $actorRoles) {
        foreach ($sets as $targetMask => $targetRoles) {
            $allowed = false;
            if ($targetMask !== 0) {
                foreach ($superior as $i => $dominates) {
                    if (($actorMask & (1 << $i)) !== 0 && ($dominates & $targetMask) === $targetMask) {
                        $allowed = true;
                        break;
                    }
                }
            }
            foreach ([false, true] as $reverse) {
                $actor = new RoleCollection($reverse ? array_reverse($actorRoles) : $actorRoles);
                $target = new RoleCollection($reverse ? array_reverse($targetRoles) : $targetRoles);
                $result = $policy->enforce($actor, new Context(['target' => $target]));
                if (($result === true) !== $allowed) {
                    test()->fail(sprintf(
                        '%s hierarchy: actor mask %d, target mask %d, reverse order %s, expected %s.',
                        $strategy, $actorMask, $targetMask, $reverse ? 'yes' : 'no', $allowed ? 'allow' : 'deny',
                    ));
                }
                if (!$allowed) {
                    expect($result)->toBeInstanceOf(DenyReason::class)
                        ->and($result->policyClass)->toBe(HierarchyPolicy::class);
                }
            }
        }
    }
})->with(['native', 'rank', 'graph', 'callback']);

/** An external role source with controllable failure and suspension boundaries. */
final class HierarchyContractRoleSource implements RoleCollectionInterface
{
    public int $reads = 0;
    public ?RuntimeException $failure = null;
    public bool $suspend = false;

    /** @param list<RoleInterface> $items */
    public function __construct(public array $items) {}

    public function getIterator(): Traversable
    {
        ++$this->reads;
        $snapshot = $this->items;
        foreach ($snapshot as $role) {
            yield $role->name => $role;
        }
        if ($this->suspend && Fiber::getCurrent() !== null) {
            Fiber::suspend('roles read');
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    public function count(): int { return count($this->items); }
    public function toArray(): array { return iterator_to_array($this); }
    public function contains(RoleInterface|RoleCollectionInterface|string $role, ContainsMode $mode = ContainsMode::ANY): bool
    {
        return (new RoleCollection($this))->contains($role, $mode);
    }
}

it('does not compare partially read role sets and preserves source failures through the enforcer', function (bool $actorFails): void {
    $high = new FakeRole('admin');
    $low = new FakeRole('reader');
    $failure = new RuntimeException('role source unavailable');
    $source = new HierarchyContractRoleSource([$actorFails ? $high : $low]);
    $source->failure = $failure;
    $comparisons = [];
    $strategy = new CallbackRoleHierarchy(static function (RoleInterface $actor, RoleInterface $target) use (&$comparisons): bool {
        $comparisons[] = [$actor, $target];

        return $actor->name === 'admin' && $target->name === 'reader';
    });
    $actor = $actorFails ? $source : $high;
    $context = new Context(['target' => $actorFails ? $low : $source]);
    $enforcer = new PolicyEnforcer(
        new ArrayPolicyProvider(new FakeContainer(), ['edit' => new HierarchyPolicy($strategy)]),
        behavior: MissingPolicyBehavior::ALLOW,
    );
    foreach (['check', 'can', 'enforce'] as $method) {
        try {
            $enforcer->{$method}('edit', $actor, $context);
            test()->fail('An incomplete role source must not produce an authorization decision.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
    }
    expect($comparisons)->toBe([])->and($source->reads)->toBe(3);
    $source->failure = null;
    expect($enforcer->can('edit', $actor, $context))->toBeTrue()
        ->and($comparisons)->toBe([[$high, $low]])
        ->and($source->reads)->toBe(4);
})->with([false, true]);

final class HierarchyContractNativeRole implements HierarchicalRoleInterface
{
    public readonly PermissionCollectionInterface $permissions;

    public function __construct(public readonly string $name, private readonly Closure $compare)
    {
        $this->permissions = new PermissionCollection();
    }

    public function outranks(RoleInterface $other): bool
    {
        return ($this->compare)($this, $other);
    }
}

it('preserves comparison failures rather than trying another candidate that would allow access', function (string $strategy, bool $domainFailure): void {
    $failure = $domainFailure
        ? new InvalidPolicyConfigurationException('hierarchy configuration unavailable')
        : new RuntimeException('hierarchy backend unavailable');
    $calls = [];
    $compare = static function (RoleInterface $actor, RoleInterface $target) use (&$calls, $failure): bool {
        $calls[] = [$actor->name, $target->name];
        if ($actor->name === 'admin' && $target->name === 'second') {
            throw $failure;
        }

        return in_array($actor->name, ['admin', 'backup'], true)
            && in_array($target->name, ['first', 'second'], true);
    };
    $actor = new RoleCollection([
        new HierarchyContractNativeRole('admin', $compare),
        new HierarchyContractNativeRole('backup', $compare),
    ]);
    $target = new RoleCollection([new FakeRole('first'), new FakeRole('second')]);
    $hierarchy = match ($strategy) {
        'native' => null,
        'callback' => new CallbackRoleHierarchy($compare),
        'external' => new readonly class($compare) implements RoleHierarchyInterface {
            public function __construct(private Closure $compare) {}
            public function outranks(RoleInterface $actor, RoleInterface $target): bool
            {
                return ($this->compare)($actor, $target);
            }
        },
    };
    $enforcer = new PolicyEnforcer(
        new ArrayPolicyProvider(new FakeContainer(), ['edit' => new HierarchyPolicy($hierarchy)]),
        behavior: MissingPolicyBehavior::ALLOW,
    );
    try {
        $enforcer->can('edit', $actor, ['target' => $target]);
        test()->fail('The failed comparison must propagate before another candidate is tried.');
    } catch (RuntimeException|InvalidPolicyConfigurationException $exception) {
        if ($strategy === 'callback' && !$domainFailure) {
            expect($exception)->toBeInstanceOf(CallbackRoleHierarchyException::class)
                ->and($exception->getPrevious())->toBe($failure);
        } else {
            expect($exception)->toBe($failure);
        }
    }
    expect($calls)->toBe([['admin', 'first'], ['admin', 'second']]);
})->with([
    ['native', false], ['native', true], ['callback', false], ['callback', true],
    ['external', false], ['external', true],
]);

it('isolates lazy role snapshots across concurrent evaluations and subsequent role changes', function (): void {
    $admin = new FakeRole('admin');
    $reader = new FakeRole('reader');
    $source = new HierarchyContractRoleSource([$admin]);
    $source->suspend = true;
    $policy = new HierarchyPolicy(new RankRoleHierarchy(['admin' => 3, 'target' => 2, 'reader' => 1]));
    $context = new Context(['target' => new FakeRole('target')]);
    $first = new Fiber(static fn () => $policy->enforce($source, $context));
    expect($first->start())->toBe('roles read');
    $source->items = [$reader];
    $second = new Fiber(static fn () => $policy->enforce($source, $context));
    expect($second->start())->toBe('roles read')
        ->and($policy->enforce($source, $context))->toBeInstanceOf(DenyReason::class);
    $second->resume();
    $first->resume();
    expect($second->getReturn())->toBeInstanceOf(DenyReason::class)
        ->and($first->getReturn())->toBeTrue();
    $source->items = [$admin];
    expect($policy->enforce($source, $context))->toBeTrue()
        ->and($source->reads)->toBe(4);
});
