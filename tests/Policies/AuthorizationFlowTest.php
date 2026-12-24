<?php

declare(strict_types=1);

use Componenta\Policy\Actor\GraphRoleHierarchy;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\GuestActorProvider;
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\AccessDenied;
use Componenta\Policy\Exception\AccessDeniedException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Policies\AllOf;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\Policies\HierarchyPolicy;
use Componenta\Policy\Policies\OneOf;
use Componenta\Policy\Policies\PermissionPolicy;
use Componenta\Policy\Policies\RolePolicy;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\Provider\AllOfPolicyProvider;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakePermission;

it('preserves each policy yielded through the same reference', function (string $composition, array $policies, true|string $expected): void {
    $rules = (static function &() use ($policies): Generator {
        $rule = $policies[0];
        yield $rule;
        $rule = $policies[1];
        yield $rule;
    })();

    $decision = $composition::of($rules)->enforce(new Guest(), new Context());

    expect($decision === true ? true : $decision->value)->toBe($expected);
})->with([
    'AND keeps the first denial' => [AllOf::class, [new Deny('first'), new Allow()], 'first'],
    'OR keeps the first grant' => [OneOf::class, [new Allow(), new Deny('last')], true],
]);

/** A role without native hierarchy or automatically aggregated grants. */
function authorizationFlowRole(string $name, array $grants = []): RoleInterface
{
    return new readonly class($name, $grants) implements RoleInterface {
        public PermissionCollectionInterface $permissions;
        public function __construct(public string $name, array $grants)
        {
            $this->permissions = new PermissionCollection(array_map(
                static fn (string $grant): FakePermission => new FakePermission($grant),
                $grants,
            ));
        }
    };
}

it('enforces combined graph and permission rules against current independent grant sources', function (): void {
    $left = authorizationFlowRole('left', ['approve']);
    $right = authorizationFlowRole('right', ['review']);
    $director = authorizationFlowRole('director');
    $personal = new PermissionCollection([new FakePermission('personal')]);
    $roles = new RoleCollection([$right]);
    $actor = new readonly class($personal, $left, $roles) implements PermissionAwareInterface, RoleAwareInterface, RoleCollectionAwareInterface {
        public function __construct(
            public PermissionCollectionInterface $permissions,
            public RoleInterface $role,
            public RoleCollectionInterface $roles,
        ) {}
    };
    $targets = new RoleCollection([authorizationFlowRole('target.a'), authorizationFlowRole('target.b')]);
    $context = new Context([HierarchyPolicy::ATTR_TARGET => $targets]);
    $graph = new GraphRoleHierarchy([
        'director' => ['left', 'right'],
        'left' => ['target.a'],
        'right' => ['target.b'],
    ]);
    $permissions = new PermissionPolicy([
        new FakePermission('approve'), new FakePermission('review'), new FakePermission('personal'),
    ]);
    $container = new FakeContainer();
    $enforcer = new PolicyEnforcer(new AllOfPolicyProvider([
        new ArrayPolicyProvider($container, ['edit' => $permissions]),
        new ArrayPolicyProvider($container, ['edit' => new HierarchyPolicy($graph)]),
    ]), behavior: MissingPolicyBehavior::ALLOW);

    // Different roles may supply different permissions, but one role must outrank every target.
    $denied = $enforcer->check('edit', $actor, $context);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->policyClass)->toBe(HierarchyPolicy::class)
        ->and($enforcer->can('edit', $actor, $context))->toBeFalse()
        ->and(fn () => $enforcer->enforce('edit', $actor, $context))->toThrow(AccessDeniedException::class);

    $roles->add($director);
    expect($enforcer->check('edit', $actor, $context))->toBeTrue()
        ->and($enforcer->can('edit', $actor, $context))->toBeTrue();
    $enforcer->enforce('edit', $actor, $context);

    $personal->remove('personal');
    $denied = $enforcer->check('edit', $actor, $context);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->policyClass)->toBe(PermissionPolicy::class)
        ->and($denied->reason->value)->toBe('Missing required permissions: personal');

    $personal->add(new FakePermission('personal'));
    $roles->remove('right');
    $denied = $enforcer->check('edit', $actor, $context);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->value)->toBe('Missing required permissions: review');

    $roles->add($right);
    $targets->add(authorizationFlowRole('unknown'));
    $denied = $enforcer->check('edit', $actor, $context);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->policyClass)->toBe(HierarchyPolicy::class);
    $targets->remove('unknown');
    expect($enforcer->can('edit', $actor, $context))->toBeTrue();
});

it('represents an anonymous actor explicitly without granting protected permissions', function (): void {
    $guest = (new GuestActorProvider())->getActor();
    $enforcer = new PolicyEnforcer(new ArrayPolicyProvider(new FakeContainer(), [
        'public' => new Allow(),
        'protected' => new RolePolicy('admin'),
    ]));

    expect($guest)->toBeInstanceOf(Guest::class)
        ->and($enforcer->can('public', $guest))->toBeTrue()
        ->and($enforcer->can('protected', $guest))->toBeFalse()
        ->and($enforcer->can('unknown', $guest))->toBeFalse();
});
