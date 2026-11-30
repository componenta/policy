<?php

declare(strict_types=1);

use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleInterface;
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


it('exports only the membership snapshot validated at the beginning of a permission collection read', function (): void {
    $added = new class implements PermissionInterface {
        public string $name = 'posts.delete';
        public function getName(): string { return $this->name; }
    };
    $original = new class implements PermissionInterface {
        public ?Closure $onRead = null;

        public function getName(): string
        {
            $callback = $this->onRead;
            $this->onRead = null;
            $callback?->__invoke();

            return 'posts.read';
        }
    };
    $collection = new PermissionCollection([$original]);
    $original->onRead = static function () use ($collection, $added): void {
        $collection->add($added);
        $added->name = 'posts.audit';
    };
    $actor = new readonly class($collection) implements PermissionAwareInterface {
        public function __construct(public PermissionCollectionInterface $permissions) {}
    };
    $policy = new PermissionPolicy(new FakePermission('posts.delete'));

    expect($policy->enforce($actor, new Context()))->toBeInstanceOf(DenyReason::class)
        ->and(fn () => $collection->toArray())->toThrow(InvalidPermissionCollectionException::class);

    $collection->remove('posts.delete');
    $collection->add($added);
    expect(array_keys($collection->toArray()))->toBe(['posts.read', 'posts.audit']);
});

it('does not export roles added during name validation until the next read', function (): void {
    $original = new class implements RoleInterface {
        public ?Closure $onRead = null;
        public string $name {
            get {
                $callback = $this->onRead;
                $this->onRead = null;
                $callback?->__invoke();

                return 'reader';
            }
        }
        public PermissionCollectionInterface $permissions;
        public function __construct() { $this->permissions = new PermissionCollection(); }
    };
    $added = new \Componenta\Policy\Tests\Fixture\FakeRole('editor');
    $collection = new RoleCollection([$original]);
    $original->onRead = static fn () => $collection->add($added);

    expect(iterator_to_array($collection))->toBe(['reader' => $original])
        ->and($collection->toArray())->toBe(['reader' => $original, 'editor' => $added]);
});

it('does not combine different receiver permission sets during an ALL containment check', function (): void {
    $collection = new PermissionCollection([new FakePermission('read')]);
    $required = new class($collection) implements PermissionCollectionInterface {
        public function __construct(private PermissionCollection $receiver) {}
        public function getIterator(): Traversable
        {
            yield 'read' => new FakePermission('read');
            $this->receiver->remove('read');
            $this->receiver->add(new FakePermission('write'));
            yield 'write' => new FakePermission('write');
        }
        public function count(): int { return 2; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(PermissionInterface|PermissionCollectionInterface|string $permission, \Componenta\Policy\ContainsMode $mode = \Componenta\Policy\ContainsMode::ANY): bool
        {
            return (new PermissionCollection($this))->contains($permission, $mode);
        }
    };

    expect($collection->contains($required, \Componenta\Policy\ContainsMode::ALL))->toBeFalse()
        ->and($collection->contains('read'))->toBeFalse()
        ->and($collection->contains('write'))->toBeTrue();
});

it('does not combine different receiver role sets during an ALL containment check', function (): void {
    $collection = new RoleCollection([new \Componenta\Policy\Tests\Fixture\FakeRole('reader')]);
    $required = new class($collection) implements \Componenta\Policy\Actor\RoleCollectionInterface {
        public function __construct(private RoleCollection $receiver) {}
        public function getIterator(): Traversable
        {
            yield 'reader' => new \Componenta\Policy\Tests\Fixture\FakeRole('reader');
            $this->receiver->remove('reader');
            $this->receiver->add(new \Componenta\Policy\Tests\Fixture\FakeRole('editor'));
            yield 'editor' => new \Componenta\Policy\Tests\Fixture\FakeRole('editor');
        }
        public function count(): int { return 2; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(RoleInterface|\Componenta\Policy\Actor\RoleCollectionInterface|string $role, \Componenta\Policy\ContainsMode $mode = \Componenta\Policy\ContainsMode::ANY): bool
        {
            return (new RoleCollection($this))->contains($role, $mode);
        }
    };

    expect($collection->contains($required, \Componenta\Policy\ContainsMode::ALL))->toBeFalse()
        ->and($collection->contains('reader'))->toBeFalse()
        ->and($collection->contains('editor'))->toBeTrue();
});
