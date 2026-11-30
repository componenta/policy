<?php

declare(strict_types=1);

use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\HierarchicalRoleInterface;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleHierarchyInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\UnsupportedRoleHierarchyException;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Policies\HierarchyPolicy;
use Componenta\Policy\Policies\PermissionPolicy;
use Componenta\Policy\Policies\RolePolicy;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeFactory;
use Componenta\Policy\Tests\Fixture\FakePermission;

final readonly class PlainHierarchyRole implements RoleInterface
{
    public PermissionCollectionInterface $permissions;

    public function __construct(public string $name)
    {
        $this->permissions = new PermissionCollection([new FakePermission('posts.read')]);
    }
}

final class NativeHierarchyProbeRole implements HierarchicalRoleInterface
{
    public PermissionCollectionInterface $permissions;
    public array $comparisons = [];

    public function __construct(public readonly string $name, private readonly array $dominates)
    {
        $this->permissions = new PermissionCollection();
    }

    public function outranks(RoleInterface $other): bool
    {
        $this->comparisons[] = $other;

        return in_array($other->name, $this->dominates, true);
    }
}

final class GraphHierarchyProbe implements RoleHierarchyInterface
{
    public array $comparisons = [];

    public function __construct(private readonly array $edges) {}

    public function outranks(RoleInterface $actor, RoleInterface $target): bool
    {
        $this->comparisons[] = [$actor, $target];

        return in_array($target->name, $this->edges[$actor->name] ?? [], true);
    }
}

function hierarchyTargetContext(object $target): Context
{
    return new Context([HierarchyPolicy::ATTR_TARGET => $target]);
}

it('allows ordinary roles to participate in role and permission policies without hierarchy methods', function (): void {
    $actor = new PlainHierarchyRole('editor');
    expect((new RolePolicy('editor'))->enforce($actor, new Context()))->toBeTrue()
        ->and((new PermissionPolicy(new FakePermission('posts.read')))->enforce($actor, new Context()))->toBeTrue();
});

it('supports native superiority over plain target roles and rejects equal and incomparable roles', function (): void {
    $actor = new NativeHierarchyProbeRole('editor', ['reader']);
    $reader = new PlainHierarchyRole('reader');
    $peer = new PlainHierarchyRole('editor');
    $unrelated = new PlainHierarchyRole('auditor');
    $policy = new HierarchyPolicy();

    expect($policy->enforce($actor, hierarchyTargetContext($reader)))->toBeTrue()
        ->and($policy->enforce($actor, hierarchyTargetContext($peer)))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce($actor, hierarchyTargetContext($unrelated)))->toBeInstanceOf(DenyReason::class)
        ->and($actor->comparisons)->toBe([$reader, $peer, $unrelated]);
});

it('rejects any unsupported actor role before comparing nonempty role sets regardless of order', function (bool $plainFirst): void {
    $plain = new PlainHierarchyRole('auditor');
    $admin = new NativeHierarchyProbeRole('admin', ['reader']);
    $roles = new RoleCollection($plainFirst ? [$plain, $admin] : [$admin, $plain]);
    $context = hierarchyTargetContext(new PlainHierarchyRole('reader'));

    try {
        (new HierarchyPolicy())->enforce($roles, $context);
        test()->fail('Unsupported actor role must fail evaluation.');
    } catch (UnsupportedRoleHierarchyException $exception) {
        expect($exception->roleType)->toBe(PlainHierarchyRole::class)
            ->and($admin->comparisons)->toBe([]);
    }
})->with([false, true]);

it('rejects a plain actor role only when native comparison is required', function (): void {
    $plain = new PlainHierarchyRole('auditor');
    $policy = new HierarchyPolicy();

    expect(fn () => $policy->enforce($plain, hierarchyTargetContext(new PlainHierarchyRole('reader'))))
        ->toThrow(UnsupportedRoleHierarchyException::class)
        ->and($policy->enforce($plain, hierarchyTargetContext(new RoleCollection())))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new RoleCollection(), hierarchyTargetContext($plain)))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new Guest(), hierarchyTargetContext($plain)))->toBeInstanceOf(DenyReason::class);
});

it('uses only the supplied strategy for both plain and hierarchical actors', function (): void {
    $actor = new NativeHierarchyProbeRole('editor', ['writer']);
    $plain = new PlainHierarchyRole('writer');
    $reader = new PlainHierarchyRole('reader');
    $strategy = new GraphHierarchyProbe(['editor' => ['reader'], 'writer' => ['reader']]);
    $policy = new HierarchyPolicy($strategy);

    expect($policy->enforce($actor, hierarchyTargetContext($reader)))->toBeTrue()
        ->and($policy->enforce($actor, hierarchyTargetContext($plain)))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce($plain, hierarchyTargetContext($reader)))->toBeTrue()
        ->and($actor->comparisons)->toBe([])
        ->and($strategy->comparisons)->toBe([[$actor, $reader], [$actor, $plain], [$plain, $reader]]);
});

it('requires one actor role to outrank every target even in a partially ordered external hierarchy', function (): void {
    $left = new PlainHierarchyRole('left');
    $right = new NativeHierarchyProbeRole('right', ['a', 'b']);
    $both = new PlainHierarchyRole('both');
    $a = new PlainHierarchyRole('a');
    $b = new PlainHierarchyRole('b');
    $strategy = new GraphHierarchyProbe(['left' => ['a'], 'right' => ['b'], 'both' => ['a', 'b']]);
    $policy = new HierarchyPolicy($strategy);
    $context = hierarchyTargetContext(new RoleCollection([$a, $b]));

    expect($policy->enforce(new RoleCollection([$left, $right]), $context))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new RoleCollection([$left, $right, $both]), $context))->toBeTrue()
        ->and($policy->enforce($both, hierarchyTargetContext($both)))->toBeInstanceOf(DenyReason::class)
        ->and($right->comparisons)->toBe([]);
});

it('does not fall back to native comparison when the external strategy fails', function (): void {
    $actor = new NativeHierarchyProbeRole('admin', ['reader']);
    $failure = new RuntimeException('Hierarchy service unavailable');
    $strategy = new class($failure) implements RoleHierarchyInterface {
        public function __construct(private readonly RuntimeException $failure) {}
        public function outranks(RoleInterface $actor, RoleInterface $target): bool
        {
            throw $this->failure;
        }
    };
    try {
        (new HierarchyPolicy($strategy))->enforce($actor, hierarchyTargetContext(new PlainHierarchyRole('reader')));
        test()->fail('Strategy failures must propagate.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure)
            ->and($actor->comparisons)->toBe([]);
    }
});

#[HierarchyPolicy]
final class NativeHierarchyAttributeTarget {}

#[Policy(HierarchyPolicy::class, ['hierarchy' => new GraphHierarchyProbe(['editor' => ['reader']])])]
final class StrategyHierarchyAttributeTarget {}

it('supports direct native attributes and factory-created policies with an explicit strategy', function (): void {
    $provider = new AttributePolicyProvider(new FakeFactory());
    $target = hierarchyTargetContext(new PlainHierarchyRole('reader'));

    expect($provider->provideFor(NativeHierarchyAttributeTarget::class)?->enforce(
        new NativeHierarchyProbeRole('editor', ['reader']), $target,
    ))->toBeTrue()
        ->and($provider->provideFor(StrategyHierarchyAttributeTarget::class)?->enforce(
            new PlainHierarchyRole('editor'), $target,
        ))->toBeTrue();
});


#[Policy(HierarchyPolicy::class)]
final class InjectedHierarchyAttributeTarget {}

it('resolves a configured external hierarchy through the real DI container without affecting native attributes', function (): void {
    $strategy = new GraphHierarchyProbe(['editor' => ['reader']]);
    $composition = (new \Componenta\Config\ConfigFactory())->create(
        new \Componenta\Config\Environment([]),
        new \Componenta\Policy\ConfigProvider(),
        static fn (): array => [
            \Componenta\Config\ConfigKey::DEPENDENCIES => [
                \Componenta\Config\ConfigKey::SERVICES => [
                    RoleHierarchyInterface::class => $strategy,
                ],
            ],
        ],
    );
    $enforcer = (new \Componenta\DI\ContainerFactory())
        ->create($composition->config, $composition->dependencies)
        ->get(\Componenta\Policy\PolicyEnforcer::class);

    $editor = new PlainHierarchyRole('editor');
    $reader = new PlainHierarchyRole('reader');
    $target = [HierarchyPolicy::ATTR_TARGET => $reader];

    expect($enforcer->can(InjectedHierarchyAttributeTarget::class, $editor, $target))->toBeTrue()
        ->and($strategy->comparisons)->toBe([[$editor, $reader]])
        ->and(fn () => $enforcer->can(NativeHierarchyAttributeTarget::class, $editor, $target))
        ->toThrow(UnsupportedRoleHierarchyException::class)
        ->and($strategy->comparisons)->toBe([[$editor, $reader]]);
});

it('retains native comparison when DI constructs the policy without a configured strategy', function (): void {
    $composition = (new \Componenta\Config\ConfigFactory())->create(
        new \Componenta\Config\Environment([]),
        new \Componenta\Policy\ConfigProvider(),
    );
    $enforcer = (new \Componenta\DI\ContainerFactory())
        ->create($composition->config, $composition->dependencies)
        ->get(\Componenta\Policy\PolicyEnforcer::class);

    $editor = new NativeHierarchyProbeRole('editor', ['reader']);
    $reader = new PlainHierarchyRole('reader');

    expect($enforcer->can(InjectedHierarchyAttributeTarget::class, $editor, [
        HierarchyPolicy::ATTR_TARGET => $reader,
    ]))->toBeTrue()
        ->and($editor->comparisons)->toBe([$reader]);
});


it('reads a changing role capability only once when comparing the same subject', function (): void {
    $actor = new class implements \Componenta\Policy\Actor\RoleAwareInterface {
        public int $reads = 0;
        public RoleInterface $role {
            get => new PlainHierarchyRole(++$this->reads === 1 ? 'reader' : 'admin');
        }
    };
    $policy = new HierarchyPolicy(new \Componenta\Policy\Actor\RankRoleHierarchy(['admin' => 2, 'reader' => 1]));

    expect($policy->enforce($actor, hierarchyTargetContext($actor)))->toBeInstanceOf(DenyReason::class)
        ->and($actor->reads)->toBe(1);
});

it('enumerates a changing collection only once when comparing the same subject', function (): void {
    $actor = new class implements \Componenta\Policy\Actor\RoleCollectionInterface {
        public int $reads = 0;
        public function getIterator(): Traversable
        {
            $name = ++$this->reads === 1 ? 'admin' : 'reader';
            yield $name => new PlainHierarchyRole($name);
        }
        public function count(): int { return 1; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(
            RoleInterface|\Componenta\Policy\Actor\RoleCollectionInterface|string $role,
            \Componenta\Policy\ContainsMode $mode = \Componenta\Policy\ContainsMode::ANY,
        ): bool {
            return (new RoleCollection($this))->contains($role, $mode);
        }
    };
    $policy = new HierarchyPolicy(new \Componenta\Policy\Actor\RankRoleHierarchy(['admin' => 2, 'reader' => 1]));

    expect($policy->enforce($actor, hierarchyTargetContext($actor)))->toBeInstanceOf(DenyReason::class)
        ->and($actor->reads)->toBe(1);
});

it('does not trust an erroneous external comparator to grant superiority over the same role instance', function (): void {
    $strategy = new class implements RoleHierarchyInterface {
        public array $comparisons = [];
        public function outranks(RoleInterface $actor, RoleInterface $target): bool
        {
            $this->comparisons[] = [$actor, $target];
            return true;
        }
    };
    $role = new PlainHierarchyRole('admin');
    $reader = new PlainHierarchyRole('reader');
    $policy = new HierarchyPolicy($strategy);

    expect($policy->enforce($role, hierarchyTargetContext($role)))->toBeInstanceOf(DenyReason::class)
        ->and($strategy->comparisons)->toBe([])
        ->and($policy->enforce($role, hierarchyTargetContext(new RoleCollection([$reader, $role]))))
        ->toBeInstanceOf(DenyReason::class)
        ->and($strategy->comparisons)->toBe([[$role, $reader]]);
});

it('preserves native capability validation and rejects an erroneous native self-comparison', function (): void {
    $plain = new PlainHierarchyRole('reader');
    $role = new NativeHierarchyProbeRole('admin', ['admin']);
    $policy = new HierarchyPolicy();

    expect(fn () => $policy->enforce($plain, hierarchyTargetContext($plain)))
        ->toThrow(UnsupportedRoleHierarchyException::class)
        ->and($policy->enforce($role, hierarchyTargetContext($role)))->toBeInstanceOf(DenyReason::class)
        ->and($role->comparisons)->toBe([]);
});


it('uses one snapshot of a lazy role collection shared by two different subjects', function (): void {
    $shared = new class implements \Componenta\Policy\Actor\RoleCollectionInterface {
        public int $reads = 0;
        public function getIterator(): Traversable
        {
            $name = ++$this->reads === 1 ? 'admin' : 'reader';
            yield $name => new PlainHierarchyRole($name);
        }
        public function count(): int { return 1; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(
            RoleInterface|\Componenta\Policy\Actor\RoleCollectionInterface|string $role,
            \Componenta\Policy\ContainsMode $mode = \Componenta\Policy\ContainsMode::ANY,
        ): bool {
            return (new RoleCollection($this))->contains($role, $mode);
        }
    };
    $actor = new readonly class($shared) implements \Componenta\Policy\Actor\RoleCollectionAwareInterface {
        public function __construct(public \Componenta\Policy\Actor\RoleCollectionInterface $roles) {}
    };
    $target = clone $actor;
    $policy = new HierarchyPolicy(new \Componenta\Policy\Actor\RankRoleHierarchy(['admin' => 2, 'reader' => 1]));

    expect($policy->enforce($actor, hierarchyTargetContext($target)))->toBeInstanceOf(DenyReason::class)
        ->and($shared->reads)->toBe(1)
        ->and($policy->enforce($actor, hierarchyTargetContext($target)))->toBeInstanceOf(DenyReason::class)
        ->and($shared->reads)->toBe(2);
});

it('does not compare the same role instance twice when it is exposed through multiple role capabilities', function (): void {
    $role = new PlainHierarchyRole('editor');
    $reader = new PlainHierarchyRole('reader');
    $actor = new readonly class($role) implements \Componenta\Policy\Actor\RoleAwareInterface, \Componenta\Policy\Actor\RoleCollectionAwareInterface {
        public \Componenta\Policy\Actor\RoleCollectionInterface $roles;
        public function __construct(public RoleInterface $role)
        {
            $this->roles = new RoleCollection([$role]);
        }
    };
    $strategy = new GraphHierarchyProbe([]);
    $policy = new HierarchyPolicy($strategy);

    expect($policy->enforce($actor, hierarchyTargetContext($reader)))->toBeInstanceOf(DenyReason::class)
        ->and($strategy->comparisons)->toBe([[$role, $reader]]);
});
