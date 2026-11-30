<?php

declare(strict_types=1);

use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyActorException;
use Componenta\Policy\Policies\RolePolicy;
use Componenta\Policy\Tests\Fixture\FakeActor;
use Componenta\Policy\Tests\Fixture\FakeMultiRoleActor;
use Componenta\Policy\Tests\Fixture\FakeRole;

beforeEach(function () {
    $this->context = new Context();
});

it('allows an actor whose role name is in the single-name allowlist', function () {
    $policy = new RolePolicy('admin');
    $actor = new FakeActor(1, new FakeRole('admin'));

    expect($policy->enforce($actor, $this->context))->toBeTrue();
});

it('allows an actor whose role name is in a multi-name allowlist', function () {
    $policy = new RolePolicy(['admin', 'moderator']);
    $actor = new FakeActor(1, new FakeRole('moderator'));

    expect($policy->enforce($actor, $this->context))->toBeTrue();
});

it('rejects non-string role names at configuration time', function (): void {
    expect(fn() => new RolePolicy(['admin', 42]))
        ->toThrow(InvalidArgumentException::class, 'role names to be strings');
});

it('keeps an empty allowlist as an explicit deny-all policy', function (): void {
    $policy = new RolePolicy([]);

    expect($policy->enforce(new FakeActor(1, new FakeRole('admin')), $this->context))
        ->toBeInstanceOf(DenyReason::class);
});

it('allows an actor whose role collection contains an allowed role', function () {
    $policy = new RolePolicy(['admin', 'moderator']);
    $actor = new FakeMultiRoleActor(1, new FakeRole('editor'), new FakeRole('moderator'));

    expect($policy->enforce($actor, $this->context))->toBeTrue();
});

it('accepts RoleCollectionInterface directly as the actor', function (): void {
    $roles = new RoleCollection([
        new FakeRole('editor'),
        new FakeRole('moderator'),
    ]);

    expect((new RolePolicy(['admin', 'moderator']))->enforce($roles, $this->context))
        ->toBeTrue();
});

it('denies an empty role collection as a valid role source', function (): void {
    expect((new RolePolicy('admin'))->enforce(new RoleCollection(), $this->context))
        ->toBeInstanceOf(DenyReason::class);
});

it('denies an actor whose role is not in the allowlist', function () {
    $policy = new RolePolicy(['admin', 'moderator']);
    $actor = new FakeActor(1, new FakeRole('guest'));

    $result = $policy->enforce($actor, $this->context);

    expect($result)->toBeInstanceOf(DenyReason::class)
        ->and($result->policyClass)->toBe(RolePolicy::class);
});

it('denies an actor whose role collection does not contain an allowed role', function () {
    $policy = new RolePolicy(['admin', 'moderator']);
    $actor = new FakeMultiRoleActor(1, new FakeRole('guest'), new FakeRole('editor'));

    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);
});

it('denies Guest as a valid anonymous actor', function () {
    expect((new RolePolicy('admin'))->enforce(new Guest(), $this->context))
        ->toBeInstanceOf(DenyReason::class);
});

it('throws when an unknown actor does not expose a role', function () {
    $policy = new RolePolicy('admin');

    expect(fn() => $policy->enforce(new stdClass(), $this->context))
        ->toThrow(InvalidPolicyActorException::class);
});

it('accepts a RoleInterface directly as the actor', function () {
    $policy = new RolePolicy('admin');

    expect($policy->enforce(new FakeRole('admin'), $this->context))->toBeTrue();
});

it('keeps the configured role allowlist independent of caller references', function (): void {
    $name = 'admin';
    $policy = new RolePolicy([&$name]);

    expect($policy->enforce(new FakeRole('admin'), $this->context))->toBeTrue()
        ->and($policy->enforce(new FakeRole('editor'), $this->context))->toBeInstanceOf(DenyReason::class);

    $name = 'editor';

    expect($policy->enforce(new FakeRole('admin'), $this->context))->toBeTrue()
        ->and($policy->enforce(new FakeRole('editor'), $this->context))->toBeInstanceOf(DenyReason::class);
});

it('checks both role capabilities and uses their current values on every evaluation', function (): void {
    $roles = new RoleCollection([new FakeRole('admin'), new FakeRole('editor')]);
    $actor = new class(new FakeRole('user'), $roles) implements RoleAwareInterface, RoleCollectionAwareInterface {
        public function __construct(
            public RoleInterface $role,
            public RoleCollectionInterface $roles,
        ) {}
    };
    $policy = new RolePolicy('admin');

    expect($policy->enforce($actor, $this->context))->toBeTrue();
    $roles->remove('admin');

    $denied = $policy->enforce($actor, $this->context);
    expect($denied)->toBeInstanceOf(DenyReason::class)
        ->and($denied->value)->toContain('user', 'editor');

    $actor->role = new FakeRole('admin');
    expect($policy->enforce($actor, $this->context))->toBeTrue();

    $actor->role = new FakeRole('user');
    $roles->remove('editor');
    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);

    $roles->add(new FakeRole('admin'));
    expect($policy->enforce($actor, $this->context))->toBeTrue()
        ->and((new RolePolicy([]))->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);
});


it('reports the direct role name actually checked rather than rereading it on denial', function (): void {
    $actor = new class implements RoleInterface {
        public int $reads = 0;
        public string $name {
            get => ++$this->reads === 1 ? 'reader' : 'admin';
        }
        public \Componenta\Policy\Permission\PermissionCollectionInterface $permissions;

        public function __construct()
        {
            $this->permissions = new \Componenta\Policy\Permission\PermissionCollection();
        }
    };
    $policy = new RolePolicy('admin');
    $result = $policy->enforce($actor, $this->context);

    expect($result)->toBeInstanceOf(DenyReason::class)
        ->and($result->value)->toBe('Actor role "reader" is not in allowed roles: admin')
        ->and($actor->reads)->toBe(1)
        ->and($policy->enforce($actor, $this->context))->toBeTrue();
});
