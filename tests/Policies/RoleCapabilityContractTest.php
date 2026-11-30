<?php

declare(strict_types=1);

use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\ContainsMode;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Policies\HierarchyPolicy;
use Componenta\Policy\Policies\PermissionPolicy;
use Componenta\Policy\Policies\RolePolicy;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakePermission;
use Componenta\Policy\Tests\Fixture\FakeRole;

it('matches role names literally across direct, single-role and collection subjects', function (string $heldName, string $differentName): void {
    $role = new FakeRole($heldName);
    $subjects = [
        $role,
        new readonly class($role) implements RoleAwareInterface {
            public function __construct(public RoleInterface $role) {}
        },
        new RoleCollection([$role]),
        new readonly class(new RoleCollection([$role])) implements RoleCollectionAwareInterface {
            public function __construct(public RoleCollectionInterface $roles) {}
        },
    ];
    $allowed = new RolePolicy([$differentName, $heldName]);
    $denied = new RolePolicy([$differentName]);
    $denyAll = new RolePolicy([]);
    $context = new Context();
    foreach ($subjects as $subject) {
        expect($allowed->enforce($subject, $context))->toBeTrue()
            ->and($denied->enforce($subject, $context))->toBeInstanceOf(DenyReason::class)
            ->and($denyAll->enforce($subject, $context))->toBeInstanceOf(DenyReason::class);
    }
})->with([
    ['1', '01'], ['0', '-0'], ['1e2', '100'], ['Read', 'read'], ['', '0'], ['admin ', 'admin'],
]);

/** A subject with four independent role/collection capabilities. */
final class CompleteRoleCapabilitySubject implements RoleInterface, RoleAwareInterface, RoleCollectionInterface, RoleCollectionAwareInterface
{
    public string $name = 'direct';
    public function __construct(
        public PermissionCollectionInterface $permissions,
        private RoleCollection $members,
        public RoleInterface $role,
        public RoleCollectionInterface $roles,
    ) {}

    public function getIterator(): Traversable { yield from $this->members; }
    public function count(): int { return count($this->members); }
    public function toArray(): array { return $this->members->toArray(); }
    public function contains(RoleInterface|RoleCollectionInterface|string $role, ContainsMode $mode = ContainsMode::ANY): bool
    {
        return $this->members->contains($role, $mode);
    }
}

it('uses all distinct role capabilities and observes revocation from each source in permission evaluation', function (): void {
    $members = new RoleCollection([new FakeRole('member', ['member'])]);
    $extra = new RoleCollection([new FakeRole('extra', ['extra'])]);
    $direct = new FakeRole('single', ['single']);
    $personal = new PermissionCollection([new FakePermission('direct')]);
    $actor = new CompleteRoleCapabilitySubject($personal, $members, $direct, $extra);
    $names = ['direct', 'single', 'member', 'extra'];
    $policy = new PermissionPolicy(array_map(static fn (string $name): FakePermission => new FakePermission($name), $names));
    $context = new Context();
    foreach ($names as $name) {
        expect((new RolePolicy($name))->enforce($actor, $context))->toBeTrue();
    }
    expect($policy->enforce($actor, $context))->toBeTrue();

    $personal->remove('direct');
    $result = $policy->enforce($actor, $context);
    expect($result)->toBeInstanceOf(DenyReason::class)->and($result->value)->toBe('Missing required permissions: direct');
    $personal->add(new FakePermission('direct'));
    $actor->role = new FakeRole('replacement');
    $result = $policy->enforce($actor, $context);
    expect($result)->toBeInstanceOf(DenyReason::class)->and($result->value)->toBe('Missing required permissions: single');
    $actor->role = $direct;
    $members->remove('member');
    $result = $policy->enforce($actor, $context);
    expect($result)->toBeInstanceOf(DenyReason::class)->and($result->value)->toBe('Missing required permissions: member');
    $members->add(new FakeRole('member', ['member']));
    $extra->remove('extra');
    $result = $policy->enforce($actor, $context);
    expect($result)->toBeInstanceOf(DenyReason::class)->and($result->value)->toBe('Missing required permissions: extra');
    $extra->add(new FakeRole('extra', ['extra']));
    expect($policy->enforce($actor, $context))->toBeTrue();
});

it('does not re-read a direct role merely because it exposes itself as a second capability', function (): void {
    $actor = new class implements RoleInterface, RoleAwareInterface {
        public int $reads = 0;
        public string $name { get => ++$this->reads === 1 ? 'reader' : 'admin'; }
        public RoleInterface $role { get => $this; }
        public PermissionCollectionInterface $permissions;

        public function __construct() { $this->permissions = new PermissionCollection(); }
    };
    $policy = new RolePolicy('admin');
    $context = new Context();
    $first = $policy->enforce($actor, $context);
    expect($first)->toBeInstanceOf(DenyReason::class)
        ->and($first->value)->toBe('Actor role "reader" is not in allowed roles: admin')
        ->and($actor->reads)->toBe(1)
        ->and($policy->enforce($actor, $context))->toBeTrue()
        ->and($actor->reads)->toBe(2);
});

it('propagates capability getter failures instead of granting through another available role', function (string $policyClass, bool $roleFails): void {
    $failure = new RuntimeException('role capability unavailable');
    $role = new FakeRole('admin', ['edit'], rank: 10);
    $actor = new class($role, $roleFails, $failure) implements RoleAwareInterface, RoleCollectionAwareInterface {
        public function __construct(private readonly RoleInterface $valid, private readonly bool $roleFails, private readonly RuntimeException $failure) {}
        public RoleInterface $role {
            get => $this->roleFails ? throw $this->failure : $this->valid;
        }
        public RoleCollectionInterface $roles {
            get => !$this->roleFails ? throw $this->failure : new RoleCollection([$this->valid]);
        }
    };
    $policy = match ($policyClass) {
        RolePolicy::class => new RolePolicy('admin'),
        PermissionPolicy::class => new PermissionPolicy(new FakePermission('edit'), ContainsMode::ANY),
        HierarchyPolicy::class => new HierarchyPolicy(),
    };
    $enforcer = new PolicyEnforcer(new ArrayPolicyProvider(new FakeContainer(), ['edit' => $policy]), behavior: MissingPolicyBehavior::ALLOW);
    $context = ['target' => new FakeRole('reader', rank: 1)];
    foreach (['check', 'can', 'enforce'] as $method) {
        try {
            $enforcer->{$method}('edit', $actor, $context);
        } catch (Throwable $exception) {
            expect($exception)->toBe($failure);
            continue;
        }
        test()->fail('An unavailable role capability must not yield an authorization decision.');
    }
})->with([
    [RolePolicy::class, false], [RolePolicy::class, true],
    [PermissionPolicy::class, false], [PermissionPolicy::class, true],
    [HierarchyPolicy::class, false], [HierarchyPolicy::class, true],
]);
