<?php

declare(strict_types=1);

use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\InvalidPermissionCollectionException;
use Componenta\Policy\Exception\InvalidRoleCollectionException;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Permission\PermissionInterface;
use Componenta\Policy\Policies\PermissionPolicy;
use Componenta\Policy\Policies\RolePolicy;
use Componenta\Policy\Tests\Fixture\FakePermission;

it('never grants a stale or renamed permission from an inconsistent built-in collection', function (): void {
    $permission = new class implements PermissionInterface {
        public string $name = 'posts.read';
        public function getName(): string { return $this->name; }
    };
    $collection = new PermissionCollection([$permission]);
    $actor = new readonly class($collection) implements PermissionAwareInterface {
        public function __construct(public PermissionCollectionInterface $permissions) {}
    };
    $policy = new PermissionPolicy(new FakePermission('posts.delete'));
    $context = new Context();

    expect($policy->enforce($actor, $context))->toBeInstanceOf(DenyReason::class);
    $permission->name = 'posts.delete';

    expect(fn () => $collection->contains('posts.read'))->toThrow(InvalidPermissionCollectionException::class)
        ->and($collection->contains('posts.delete'))->toBeFalse()
        ->and(fn () => $collection->toArray())->toThrow(InvalidPermissionCollectionException::class)
        ->and(fn () => $policy->enforce($actor, $context))->toThrow(InvalidPermissionCollectionException::class);

    $collection->remove('posts.read');
    $collection->add($permission);
    expect($collection->contains('posts.read'))->toBeFalse()
        ->and($policy->enforce($actor, $context))->toBeTrue();
});

it('does not authorize an outdated role index and allows explicit re-registration', function (): void {
    $role = new class implements RoleInterface {
        public string $name = 'admin';
        public PermissionCollectionInterface $permissions;
        public function __construct() { $this->permissions = new PermissionCollection(); }
        public function outranks(RoleAwareInterface|RoleInterface $other): bool { return false; }
    };
    $collection = new RoleCollection([$role]);
    $admin = new RolePolicy('admin');
    $context = new Context();
    expect($admin->enforce($collection, $context))->toBeTrue();

    $role->name = 'reader';

    expect(fn () => $collection->contains('admin'))->toThrow(InvalidRoleCollectionException::class)
        ->and(fn () => $collection->toArray())->toThrow(InvalidRoleCollectionException::class)
        ->and(fn () => $admin->enforce($collection, $context))->toThrow(InvalidRoleCollectionException::class);

    $collection->remove('admin');
    $collection->add($role);
    expect($admin->enforce($collection, $context))->toBeInstanceOf(DenyReason::class)
        ->and((new RolePolicy('reader'))->enforce($collection, $context))->toBeTrue();
});

it('does not confuse numeric canonical names with distinct strings', function (): void {
    $one = new FakePermission('1');
    $padded = new FakePermission('01');
    $permissions = new PermissionCollection([$one, $padded]);
    expect($permissions->contains('1'))->toBeTrue()
        ->and($permissions->contains('01'))->toBeTrue()
        ->and(iterator_to_array($permissions))->toHaveCount(2);
    $permissions->remove('1');
    expect($permissions->contains('01'))->toBeTrue()
        ->and($permissions->contains('1'))->toBeFalse();
});
