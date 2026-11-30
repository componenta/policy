<?php

declare(strict_types=1);

use Componenta\Identity\IdentityInterface;
use Componenta\Identity\Uuid;
use Componenta\Policy\Actor\CallbackRoleHierarchy;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\AccessDenied;
use Componenta\Policy\Exception\AccessDeniedException;
use Componenta\Policy\Exception\CallbackPolicyException;
use Componenta\Policy\Exception\CallbackRoleHierarchyException;
use Componenta\Policy\Exception\ContextCapacityException;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidActionIdException;
use Componenta\Policy\Exception\InvalidPermissionCollectionException;
use Componenta\Policy\Exception\InvalidPolicyActorException;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Exception\InvalidPolicyContextAttributeException;
use Componenta\Policy\Exception\InvalidPolicyFactoryResultException;
use Componenta\Policy\Exception\InvalidRoleCollectionException;
use Componenta\Policy\Exception\MissingPolicyContextAttributeException;
use Componenta\Policy\Exception\PolicyExceptionInterface;
use Componenta\Policy\Exception\PolicyProviderCapacityException;
use Componenta\Policy\Exception\UnsupportedRoleHierarchyException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Permission\PermissionInterface;
use Componenta\Policy\Policies\CallbackPolicy;
use Componenta\Policy\Policies\HierarchyPolicy;
use Componenta\Policy\Policies\OwnerPolicy;
use Componenta\Policy\Policies\PermissionPolicy;
use Componenta\Policy\Policies\RolePolicy;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\CompositePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeOwnable;
use Componenta\Policy\Tests\Fixture\FakePermission;
use Componenta\Policy\Tests\Fixture\FakeRole;

it('reports unsupported actor capabilities as structured policy errors in every enforcer flow', function (string $policyClass, array $expectedTypes): void {
    $policy = match ($policyClass) {
        RolePolicy::class => new RolePolicy('admin'),
        PermissionPolicy::class => new PermissionPolicy(new FakePermission('edit')),
        HierarchyPolicy::class => new HierarchyPolicy(),
        OwnerPolicy::class => new OwnerPolicy(),
    };
    $context = new Context([
        'target' => new FakeRole('reader'),
        'resource' => new FakeOwnable(Uuid::fromString('12345678-9abc-7000-8000-000000000001')),
    ]);
    $enforcer = new PolicyEnforcer(
        new ArrayPolicyProvider(new FakeContainer(), ['edit' => $policy]),
        behavior: MissingPolicyBehavior::ALLOW,
    );
    $actor = new stdClass();
    sort($expectedTypes);
    foreach (['check', 'can', 'enforce'] as $method) {
        try {
            $enforcer->{$method}('edit', $actor, $context);
        } catch (Throwable $exception) {
            expect($exception)->toBeInstanceOf(PolicyExceptionInterface::class)
                ->and($exception)->toBeInstanceOf(InvalidPolicyActorException::class)
                ->and($exception->actualType)->toBe(stdClass::class);
            $types = explode('|', $exception->expectedType);
            sort($types);
            expect($types)->toBe($expectedTypes);
            continue;
        }
        test()->fail('Unsupported actors must produce an evaluation error in ' . $method);
    }
})->with([
    [RolePolicy::class, [RoleAwareInterface::class, RoleCollectionAwareInterface::class, RoleInterface::class, RoleCollectionInterface::class]],
    [PermissionPolicy::class, [PermissionAwareInterface::class, RoleAwareInterface::class, RoleCollectionAwareInterface::class, RoleCollectionInterface::class]],
    [HierarchyPolicy::class, [RoleAwareInterface::class, RoleCollectionAwareInterface::class, RoleInterface::class, RoleCollectionInterface::class]],
    [OwnerPolicy::class, [IdentityInterface::class]],
]);

it('reports absent and invalid hierarchy targets before accessing actor capabilities', function (array $attributes, ?string $actualType): void {
    $actor = new class implements RoleAwareInterface {
        public int $reads = 0;
        public RoleInterface $role {
            get {
                ++$this->reads;
                throw new LogicException('Actor role must not be read before target validation.');
            }
        }
    };
    $enforcer = new PolicyEnforcer(
        new ArrayPolicyProvider(new FakeContainer(), ['edit' => new HierarchyPolicy()]),
        behavior: MissingPolicyBehavior::ALLOW,
    );
    $expectedTypes = [RoleAwareInterface::class, RoleCollectionAwareInterface::class, RoleInterface::class, RoleCollectionInterface::class];
    sort($expectedTypes);
    foreach ([$actor, new Guest()] as $subject) {
        try {
            $enforcer->can('edit', $subject, $attributes);
        } catch (Throwable $exception) {
            expect($exception)->toBeInstanceOf(PolicyExceptionInterface::class)
                ->and($exception)->toBeInstanceOf($actualType === null
                    ? MissingPolicyContextAttributeException::class : InvalidPolicyContextAttributeException::class)
                ->and($exception->attribute)->toBe('target');
            $types = explode('|', $exception->expectedType);
            sort($types);
            expect($types)->toBe($expectedTypes);
            if ($actualType !== null) {
                expect($exception->actualType)->toBe($actualType);
            }
            continue;
        }
        test()->fail('Malformed targets must not be converted to an authorization decision.');
    }
    expect($actor->reads)->toBe(0);
})->with([
    'absent' => [[], null],
    'explicit null' => [['target' => null], 'null'],
    'scalar' => [['target' => 42], 'int'],
    'unrelated object' => [['target' => new stdClass()], stdClass::class],
]);

it('exposes each library failure through the public policy exception boundary', function (string $boundary, string $exceptionClass): void {
    $actor = new FakeRole('admin', ['edit']);
    $target = new FakeRole('reader');
    $context = new Context(['target' => $target]);
    $container = new FakeContainer();
    $operation = match ($boundary) {
        'invalid action' => static fn () => (new ArrayPolicyProvider($container))->provideFor('0'),
        'configuration' => static fn () => new PermissionPolicy([]),
        'invalid permission' => static function () use ($context): void {
            $permission = new class implements PermissionInterface {
                public string $name = 'edit';
                public function getName(): string { return $this->name; }
            };
            $permissions = new PermissionCollection([$permission]);
            $permission->name = 'renamed';
            $permissionActor = new readonly class($permissions) implements PermissionAwareInterface {
                public function __construct(public PermissionCollectionInterface $permissions) {}
            };
            (new PermissionPolicy(new FakePermission('edit')))->enforce($permissionActor, $context);
        },
        'invalid role' => static function () use ($context): void {
            $role = new class implements RoleInterface {
                public string $name = 'admin';
                public PermissionCollectionInterface $permissions;
                public function __construct() { $this->permissions = new PermissionCollection(); }
            };
            $roles = new RoleCollection([$role]);
            $role->name = 'reader';
            (new RolePolicy('admin'))->enforce($roles, $context);
        },
        'unsupported hierarchy' => static function () use ($context): void {
            $plain = new readonly class implements RoleInterface {
                public string $name;
                public PermissionCollectionInterface $permissions;
                public function __construct()
                {
                    $this->name = 'plain';
                    $this->permissions = new PermissionCollection();
                }
            };
            (new HierarchyPolicy())->enforce($plain, $context);
        },
        'callback result' => static fn () => (new CallbackPolicy(static fn () => false))->enforce($actor, $context),
        'hierarchy callback result' => static fn () => (new CallbackRoleHierarchy(static fn () => 1))->outranks($actor, $target),
        'invalid factory result' => static fn () => (new ArrayPolicyProvider($container, ['edit' => static fn () => null]))->provideFor('edit'),
        'context capacity' => static fn () => new Context(array_fill(0, 100_001, null)),
        'provider capacity' => static fn () => (new CompositePolicyProvider(array_fill(0, 10_001, new ArrayPolicyProvider($container))))->provideFor('edit'),
    };
    try {
        $operation();
    } catch (Throwable $exception) {
        expect($exception)->toBeInstanceOf(PolicyExceptionInterface::class)
            ->and($exception)->toBeInstanceOf($exceptionClass);
        return;
    }
    test()->fail('Expected a policy exception at boundary ' . $boundary);
})->with([
    ['invalid action', InvalidActionIdException::class],
    ['configuration', InvalidPolicyConfigurationException::class],
    ['invalid permission', InvalidPermissionCollectionException::class],
    ['invalid role', InvalidRoleCollectionException::class],
    ['unsupported hierarchy', UnsupportedRoleHierarchyException::class],
    ['callback result', CallbackPolicyException::class],
    ['hierarchy callback result', CallbackRoleHierarchyException::class],
    ['invalid factory result', InvalidPolicyFactoryResultException::class],
    ['context capacity', ContextCapacityException::class],
    ['provider capacity', PolicyProviderCapacityException::class],
]);

it('preserves application policy errors that describe an attribute without imposing a type', function (): void {
    $failure = new MissingPolicyContextAttributeException('tenant');
    $enforcer = new PolicyEnforcer(new ArrayPolicyProvider(new FakeContainer(), [
        'edit' => new CallbackPolicy(static fn () => throw $failure),
    ]), behavior: MissingPolicyBehavior::ALLOW);
    try {
        $enforcer->enforce('edit', new stdClass());
    } catch (Throwable $exception) {
        expect($exception)->toBe($failure)
            ->and($exception->attribute)->toBe('tenant')
            ->and($exception->expectedType)->toBeNull()
            ->and($exception->getMessage())->toBe('Required policy context attribute "tenant" is missing.');
        return;
    }
    test()->fail('The application policy error must propagate unchanged.');
});

it('keeps authorization denials distinct from policy evaluation errors and retains a caller-supplied exception code', function (): void {
    $actor = new stdClass();
    $context = new Context(['resource' => new stdClass()]);
    $reason = new DenyReason('0', 'ApplicationPolicy');
    $enforcer = new PolicyEnforcer(new ArrayPolicyProvider(new FakeContainer(), [
        'edit' => new CallbackPolicy(static fn () => $reason),
    ]));
    $denied = $enforcer->check('edit', $actor, $context);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason)->toBe($reason)
        ->and((string) $denied->reason)->toBe('0');

    $previous = new RuntimeException('external reason');
    $exception = new AccessDeniedException($denied, 451, $previous);
    expect($exception->denied)->toBe($denied)
        ->and($exception->getCode())->toBe(451)
        ->and($exception->getPrevious())->toBe($previous)
        ->and($exception instanceof PolicyExceptionInterface)->toBeFalse();
    try {
        $enforcer->enforce('edit', $actor, $context);
    } catch (Throwable $error) {
        expect($error)->toBeInstanceOf(AccessDeniedException::class)
            ->and($error instanceof PolicyExceptionInterface)->toBeFalse()
            ->and($error->denied->reason)->toBe($reason)
            ->and($error->denied->actor)->toBe($actor)
            ->and($error->denied->context)->toBe($context)
            ->and($error->getCode())->toBe(403);
        return;
    }
    test()->fail('Explicit denial must throw AccessDeniedException.');
});
