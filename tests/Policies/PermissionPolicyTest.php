<?php

declare(strict_types=1);

use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Actor\RoleAwareInterface;
use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\Actor\RoleCollectionAwareInterface;
use Componenta\Policy\Actor\RoleCollectionInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\ContainsMode;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyActorException;
use Componenta\Policy\Exception\InvalidPermissionCollectionException;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Permission\PermissionInterface;
use Componenta\Policy\Policies\PermissionPolicy;
use Componenta\Policy\Tests\Fixture\FakeActor;
use Componenta\Policy\Tests\Fixture\FakeMultiRoleActor;
use Componenta\Policy\Tests\Fixture\FakePermission;
use Componenta\Policy\Tests\Fixture\FakeRole;

beforeEach(function () {
    $this->context = new Context();
});

it('allows when the role contains the single required permission', function () {
    $actor = new FakeActor(1, new FakeRole('editor', ['posts.create']));

    expect((new PermissionPolicy(new FakePermission('posts.create')))->enforce($actor, $this->context))
        ->toBeTrue();
});

it('denies when the role lacks the required permission', function () {
    $actor = new FakeActor(1, new FakeRole('editor', ['posts.create']));

    $result = (new PermissionPolicy(new FakePermission('posts.delete')))->enforce($actor, $this->context);

    expect($result)->toBeInstanceOf(DenyReason::class)
        ->and((string) $result)->toContain('posts.delete');
});

describe('mode=All', function () {
    it('allows only when every permission is present', function () {
        $actor = new FakeActor(1, new FakeRole('editor', ['posts.update', 'posts.publish']));

        $policy = new PermissionPolicy([
            new FakePermission('posts.update'),
            new FakePermission('posts.publish'),
        ]);

        expect($policy->enforce($actor, $this->context))->toBeTrue();
    });

    it('denies and reports the missing permission in the denial message', function () {
        $actor = new FakeActor(1, new FakeRole('editor', ['posts.update']));

        $policy = new PermissionPolicy([
            new FakePermission('posts.update'),
            new FakePermission('posts.publish'),
        ]);

        $result = $policy->enforce($actor, $this->context);

        expect($result)->toBeInstanceOf(DenyReason::class)
            ->and((string) $result)->toContain('posts.publish');
    });

    it('merges permissions from every role in a role collection', function () {
        $actor = new FakeMultiRoleActor(
            1,
            new FakeRole('writer', ['posts.update']),
            new FakeRole('publisher', ['posts.publish']),
        );

        $policy = new PermissionPolicy([
            new FakePermission('posts.update'),
            new FakePermission('posts.publish'),
        ]);

        expect($policy->enforce($actor, $this->context))->toBeTrue();
    });
});

describe('mode=Any', function () {
    it('allows when at least one permission is present', function () {
        $actor = new FakeActor(1, new FakeRole('editor', ['moderator.access']));

        $policy = new PermissionPolicy(
            [new FakePermission('admin.access'), new FakePermission('moderator.access')],
            ContainsMode::ANY,
        );

        expect($policy->enforce($actor, $this->context))->toBeTrue();
    });

    it('denies when none of the permissions are present', function () {
        $actor = new FakeActor(1, new FakeRole('editor', ['other']));

        $policy = new PermissionPolicy(
            [new FakePermission('admin.access'), new FakePermission('moderator.access')],
            ContainsMode::ANY,
        );

        expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);
    });
});

it('treats an empty direct role collection as a valid permission source', function (): void {
    expect((new PermissionPolicy(new FakePermission('x')))->enforce(
        new RoleCollection(),
        $this->context,
    ))->toBeInstanceOf(DenyReason::class);
});

it('treats an empty RoleCollectionAware actor as a valid permission source', function (): void {
    $actor = new readonly class implements RoleCollectionAwareInterface {
        public RoleCollectionInterface $roles;

        public function __construct()
        {
            $this->roles = new RoleCollection();
        }
    };

    expect((new PermissionPolicy(new FakePermission('x')))->enforce($actor, $this->context))
        ->toBeInstanceOf(DenyReason::class);
});

it('denies Guest as a valid anonymous actor', function () {
    expect((new PermissionPolicy(new FakePermission('x')))->enforce(new Guest(), $this->context))
        ->toBeInstanceOf(DenyReason::class);
});

it('throws when an unknown actor does not expose a permission set', function () {
    expect(fn() => (new PermissionPolicy(new FakePermission('x')))->enforce(new stdClass(), $this->context))
        ->toThrow(InvalidPolicyActorException::class);
});

it('throws when the permission list is empty', function () {
    expect(fn() => new PermissionPolicy([]))->toThrow(InvalidArgumentException::class);
});

it('throws when the array contains non-PermissionInterface values', function () {
    expect(fn() => new PermissionPolicy(['string-not-allowed']))->toThrow(InvalidArgumentException::class);
});

it('keeps required permission names independent of subsequent collection mutations', function (ContainsMode $mode): void {
    $required = new \Componenta\Policy\Permission\PermissionCollection([new FakePermission('posts.delete')]);
    $policy = new PermissionPolicy($required, $mode);
    $unauthorized = new FakeActor(1, new FakeRole('editor', ['posts.update']));
    $authorized = new FakeActor(2, new FakeRole('admin', ['posts.delete']));

    expect($policy->enforce($unauthorized, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce($authorized, $this->context))->toBeTrue();

    $required->remove('posts.delete');

    expect($policy->enforce($unauthorized, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce($authorized, $this->context))->toBeTrue();

    $required->add(new FakePermission('posts.update'));

    expect($policy->enforce($unauthorized, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce($authorized, $this->context))->toBeTrue();
})->with([ContainsMode::ALL, ContainsMode::ANY]);

it('captures the canonical required permission name even when the supplied object is mutable', function (): void {
    $permission = new class implements \Componenta\Policy\Permission\PermissionInterface {
        public string $name = 'posts.delete';

        public function getName(): string
        {
            return $this->name;
        }
    };
    $policy = new PermissionPolicy($permission);
    $permission->name = 'posts.update';

    expect($policy->enforce(new FakeActor(1, new FakeRole('editor', ['posts.update'])), $this->context))
        ->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new FakeActor(2, new FakeRole('admin', ['posts.delete'])), $this->context))
        ->toBeTrue();
});

it('continues to read the current permissions held by an actor on every check', function (): void {
    $held = new \Componenta\Policy\Permission\PermissionCollection();
    $actor = new readonly class ($held) implements \Componenta\Policy\Actor\PermissionAwareInterface {
        public function __construct(public \Componenta\Policy\Permission\PermissionCollectionInterface $permissions) {}
    };
    $policy = new PermissionPolicy(new FakePermission('posts.update'));

    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);
    $held->add(new FakePermission('posts.update'));
    expect($policy->enforce($actor, $this->context))->toBeTrue();
    $held->remove('posts.update');
    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);
});

final class CountingPolicyPermissions implements PermissionCollectionInterface
{
    public int $reads = 0;

    public function __construct(public PermissionCollection $inner) {}

    public function getIterator(): Traversable
    {
        ++$this->reads;
        yield from $this->inner;
    }

    public function count(): int { return count($this->inner); }
    public function toArray(): array { return $this->inner->toArray(); }

    public function contains(
        PermissionInterface|PermissionCollectionInterface|string $permission,
        ContainsMode $mode = ContainsMode::ANY,
    ): bool {
        return $this->inner->contains($permission, $mode);
    }
}

it('retains the required names from a custom collection after it changes', function (): void {
    $required = new CountingPolicyPermissions(new PermissionCollection([
        new FakePermission('posts.edit'),
        new FakePermission('posts.publish'),
    ]));
    $policy = new PermissionPolicy($required);
    $required->inner->remove('posts.publish');

    $editor = new FakeActor(1, new FakeRole('editor', ['posts.edit']));
    $publisher = new FakeActor(2, new FakeRole('publisher', ['posts.edit', 'posts.publish']));
    expect($policy->enforce($editor, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce($publisher, $this->context))->toBeTrue()
        ->and($required->reads)->toBe(1);
});

it('inspects a permission collection shared by direct and role capabilities once per check', function (): void {
    $permission = new FakePermission('posts.update');
    $held = new CountingPolicyPermissions(new PermissionCollection([$permission]));
    $actor = new class($held) implements PermissionAwareInterface, RoleAwareInterface {
        public RoleInterface $role;
        public function __construct(public PermissionCollectionInterface $permissions)
        {
            $this->role = new class($permissions) implements RoleInterface {
                public string $name = 'editor';
                public function __construct(public PermissionCollectionInterface $permissions) {}
            };
        }
    };
    $policy = new PermissionPolicy($permission);

    expect($policy->enforce($actor, $this->context))->toBeTrue()
        ->and($held->reads)->toBe(1);
    $held->inner->remove('posts.update');
    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($held->reads)->toBe(2);
    $held->inner->add($permission);
    expect($policy->enforce($actor, $this->context))->toBeTrue()
        ->and($held->reads)->toBe(3);
});

it('does not enumerate a direct role collection twice if it exposes itself', function (): void {
    $actor = new class implements RoleCollectionInterface, RoleCollectionAwareInterface {
        public int $reads = 0;
        public RoleCollectionInterface $roles { get => $this; }

        public function getIterator(): Traversable
        {
            ++$this->reads;
            yield 'editor' => new FakeRole('editor', ['posts.update']);
        }

        public function count(): int { return 1; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(
            RoleInterface|RoleCollectionInterface|string $role,
            ContainsMode $mode = ContainsMode::ANY,
        ): bool {
            return (new RoleCollection($this))->contains($role, $mode);
        }
    };

    expect((new PermissionPolicy(new FakePermission('posts.update')))->enforce($actor, $this->context))
        ->toBeTrue()
        ->and($actor->reads)->toBe(1);
});

it('matches numeric permission names without conflating distinct strings', function (): void {
    $actor = new FakeActor(1, new FakeRole('editor', ['0', '1', '01']));
    $policy = new PermissionPolicy([new FakePermission('0'), new FakePermission('1'), new FakePermission('01')]);

    expect($policy->enforce($actor, $this->context))->toBeTrue()
        ->and((new PermissionPolicy(new FakePermission('001')))->enforce($actor, $this->context))
        ->toBeInstanceOf(DenyReason::class);
});


it('matches required names in built-in collections without reading an already validated name twice', function (): void {
    $permission = new class implements \Componenta\Policy\Permission\PermissionInterface {
        public int $reads = 0;
        public function getName(): string { ++$this->reads; return 'posts.read'; }
    };
    $held = new \Componenta\Policy\Permission\PermissionCollection([$permission]);
    $actor = new readonly class($held) implements \Componenta\Policy\Actor\PermissionAwareInterface {
        public function __construct(public \Componenta\Policy\Permission\PermissionCollectionInterface $permissions) {}
    };
    $policy = new PermissionPolicy(new FakePermission('posts.read'));
    $permission->reads = 0;

    expect($policy->enforce($actor, new Context()))->toBeTrue()
        ->and($permission->reads)->toBe(1);

    $held->remove('posts.read');
    expect($policy->enforce($actor, new Context()))->toBeInstanceOf(DenyReason::class)
        ->and($permission->reads)->toBe(1);
});


it('propagates a permission source failure even when another source could grant access', function (): void {
    $failure = new RuntimeException('Permission source unavailable');
    $held = new class($failure) implements \Componenta\Policy\Permission\PermissionCollectionInterface {
        public function __construct(private RuntimeException $failure) {}
        public function getIterator(): Traversable
        {
            yield new FakePermission('posts.read');
            throw $this->failure;
        }
        public function count(): int { return 1; }
        public function toArray(): array { throw $this->failure; }
        public function contains(
            \Componenta\Policy\Permission\PermissionInterface|\Componenta\Policy\Permission\PermissionCollectionInterface|string $permission,
            ContainsMode $mode = ContainsMode::ANY,
        ): bool {
            throw $this->failure;
        }
    };
    $actor = new readonly class($held) implements \Componenta\Policy\Actor\PermissionAwareInterface, \Componenta\Policy\Actor\RoleAwareInterface {
        public \Componenta\Policy\Actor\RoleInterface $role;
        public function __construct(public \Componenta\Policy\Permission\PermissionCollectionInterface $permissions)
        {
            $this->role = new FakeRole('editor', ['posts.read']);
        }
    };
    $policy = new PermissionPolicy(new FakePermission('posts.read'), ContainsMode::ANY);

    try {
        $policy->enforce($actor, new Context());
        test()->fail('An unavailable permission source must not produce an allow decision.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure);
    }
});


it('matches a large required set across sparse collections without losing any role source', function (ContainsMode $mode): void {
    $roles = new RoleCollection();
    $required = [];
    for ($i = 0; $i < 128; ++$i) {
        $name = 'permission.' . $i;
        $roles->add(new FakeRole('role.' . $i, [$name]));
        $required[] = new FakePermission($name);
    }
    $policy = new PermissionPolicy($required, $mode);

    expect($policy->enforce($roles, $this->context))->toBeTrue();

    $roles->remove('role.127');
    $result = $policy->enforce($roles, $this->context);
    if ($mode === ContainsMode::ALL) {
        expect($result)->toBeInstanceOf(DenyReason::class)
            ->and($result->value)->toContain('permission.127');
    } else {
        expect($result)->toBeTrue();
    }

    expect($policy->enforce(new RoleCollection(), $this->context))
        ->toBeInstanceOf(DenyReason::class);
})->with([ContainsMode::ALL, ContainsMode::ANY]);


it('never merges different permission snapshots of the same role exposed through both capabilities', function (): void {
    $role = new class implements RoleInterface {
        public string $name = 'editor';
        public int $reads = 0;
        public PermissionCollectionInterface $permissions {
            get => new PermissionCollection([new FakePermission(++$this->reads === 1 ? 'read' : 'write')]);
        }
    };
    $actor = new readonly class($role) implements RoleAwareInterface, RoleCollectionAwareInterface {
        public RoleCollectionInterface $roles;
        public function __construct(public RoleInterface $role)
        {
            $this->roles = new RoleCollection([$role]);
        }
    };
    $policy = new PermissionPolicy([new FakePermission('read'), new FakePermission('write')]);

    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($role->reads)->toBe(1);

    // Every new evaluation reads the role again and observes the current grants.
    expect((new PermissionPolicy(new FakePermission('write')))->enforce($actor, $this->context))->toBeTrue()
        ->and($role->reads)->toBe(2)
        ->and((new PermissionPolicy(new FakePermission('read')))->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($role->reads)->toBe(3);
});

it('reads a direct role only once even when that role occurs in its own role collection', function (): void {
    $role = new class implements RoleInterface, RoleCollectionAwareInterface {
        public string $name = 'editor';
        public int $reads = 0;
        public PermissionCollectionInterface $permissions {
            get => new PermissionCollection([new FakePermission(++$this->reads === 1 ? 'read' : 'write')]);
        }
        public RoleCollectionInterface $roles {
            get => new RoleCollection([$this]);
        }
    };
    $policy = new PermissionPolicy([new FakePermission('read'), new FakePermission('write')]);

    expect($policy->enforce($role, $this->context))->toBeInstanceOf(DenyReason::class)
        ->and($role->reads)->toBe(1);
});

it('combines permissions from distinct role instances with equal names without deduplicating by name', function (): void {
    $direct = new FakeRole('editor', ['read']);
    $collectionRole = new FakeRole('editor', ['write']);
    $actor = new readonly class($direct, $collectionRole) implements RoleAwareInterface, RoleCollectionAwareInterface {
        public RoleCollectionInterface $roles;
        public function __construct(public RoleInterface $role, RoleInterface $collectionRole)
        {
            $this->roles = new RoleCollection([$collectionRole]);
        }
    };

    expect((new PermissionPolicy([new FakePermission('read'), new FakePermission('write')]))->enforce($actor, $this->context))
        ->toBeTrue();
});


it('does not confuse successive lazy role instances when PHP reuses released object IDs', function (): void {
    $roles = new class implements RoleCollectionInterface {
        public function getIterator(): Traversable
        {
            for ($i = 0; $i < 32; ++$i) {
                yield 'role.' . $i => new FakeRole('role.' . $i, ['permission.' . $i]);
            }
        }
        public function count(): int { return 32; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(
            RoleInterface|RoleCollectionInterface|string $role,
            ContainsMode $mode = ContainsMode::ANY,
        ): bool {
            return (new RoleCollection($this))->contains($role, $mode);
        }
    };
    $required = [];
    for ($i = 0; $i < 32; ++$i) {
        $required[] = new FakePermission('permission.' . $i);
    }

    expect((new PermissionPolicy($required))->enforce($roles, $this->context))->toBeTrue();
});


it('captures only the validated canonical names of required built-in collection entries', function (): void {
    $required = new class implements PermissionInterface {
        public int $reads = 0;
        public function getName(): string
        {
            return ++$this->reads <= 2 ? 'posts.delete' : 'posts.read';
        }
    };
    $policy = new PermissionPolicy(new PermissionCollection([$required]));

    expect($required->reads)->toBe(2)
        ->and($policy->enforce(new FakeRole('reader', ['posts.read']), $this->context))
        ->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new FakeRole('admin', ['posts.delete']), $this->context))
        ->toBeTrue();
});

it('captures a single permission requirement without registering it in a temporary collection', function (): void {
    $required = new class implements PermissionInterface {
        public int $reads = 0;
        public string $name = 'posts.delete';
        public function getName(): string
        {
            ++$this->reads;

            return $this->name;
        }
    };

    $policy = new PermissionPolicy($required);
    $required->name = 'posts.read';

    expect($required->reads)->toBe(1)
        ->and($policy->enforce(new FakeRole('reader', ['posts.read']), $this->context))
        ->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new FakeRole('admin', ['posts.delete']), $this->context))
        ->toBeTrue();
});

it('keeps the validated permission entries when a name lookup replaces a later array slot', function (): void {
    $required = new FakePermission('posts.publish');
    $first = new class($required) implements PermissionInterface {
        public function __construct(private PermissionInterface &$next) {}

        public function getName(): string
        {
            $this->next = new FakePermission('posts.read');

            return 'posts.edit';
        }
    };

    $policy = new PermissionPolicy([$first, &$required]);

    expect($required->getName())->toBe('posts.read')
        ->and($policy->enforce(new FakeRole('editor', ['posts.edit', 'posts.read']), $this->context))
        ->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new FakeRole('publisher', ['posts.edit', 'posts.publish']), $this->context))
        ->toBeTrue();
});

it('captures array requirements once per entry while retaining distinct numeric names', function (): void {
    $one = new class implements PermissionInterface {
        public int $reads = 0;
        public function getName(): string { ++$this->reads; return '1'; }
    };
    $padded = new class implements PermissionInterface {
        public int $reads = 0;
        public function getName(): string { ++$this->reads; return '01'; }
    };
    $policy = new PermissionPolicy([$one, $padded]);

    expect($one->reads)->toBe(1)
        ->and($padded->reads)->toBe(1)
        ->and($policy->enforce(new FakeRole('editor', ['1', '01']), $this->context))->toBeTrue()
        ->and($policy->enforce(new FakeRole('reader', ['1']), $this->context))->toBeInstanceOf(DenyReason::class);
});


it('reuses the requirement index without retaining matches across checks', function (ContainsMode $mode): void {
    $required = array_map(static fn (string $name): FakePermission => new FakePermission($name), ['01', '1', '0', '-0', '01']);
    $policy = new PermissionPolicy($required, $mode);
    $held = new PermissionCollection();
    $actor = new readonly class($held) implements PermissionAwareInterface {
        public function __construct(public PermissionCollectionInterface $permissions) {}
    };

    foreach ($required as $permission) {
        $held->add($permission);
    }
    expect($policy->enforce($actor, $this->context))->toBeTrue();

    foreach ($required as $permission) {
        $held->remove($permission);
    }
    $result = $policy->enforce($actor, $this->context);
    expect($result)->toBeInstanceOf(DenyReason::class)
        ->and($result->value)->toBe(($mode === ContainsMode::ALL
            ? 'Missing required permissions: '
            : 'Requires at least one of permissions: ') . '01, 1, 0, -0');

    $held->add(new FakePermission('1'));
    $result = $policy->enforce($actor, $this->context);
    if ($mode === ContainsMode::ALL) {
        expect($result)->toBeInstanceOf(DenyReason::class)
            ->and($result->value)->toBe('Missing required permissions: 01, 0, -0');
    } else {
        expect($result)->toBeTrue();
    }

    $held->remove('1');
    expect($policy->enforce($actor, $this->context))->toBeInstanceOf(DenyReason::class);
})->with([ContainsMode::ANY, ContainsMode::ALL]);


it('evaluates a late permission match and retains the complete requirement order on ANY denial', function (): void {
    $names = array_map(static fn (int $i): string => 'p.' . $i, range(1, 128));
    $required = array_map(static fn (string $name): FakePermission => new FakePermission($name), $names);
    $policy = new PermissionPolicy($required, ContainsMode::ANY);

    expect($policy->enforce(new FakeRole('reader', ['p.128']), $this->context))->toBeTrue();
    $result = $policy->enforce(new FakeRole('reader', ['other']), $this->context);

    expect($result)->toBeInstanceOf(DenyReason::class)
        ->and($result->value)->toBe('Requires at least one of permissions: ' . implode(', ', $names));
});


it('preserves independent membership and denial order for all subsets of numeric-looking permission names', function (ContainsMode $mode): void {
    $names = ['0', '-0', '01', '1'];
    $sets = [];
    for ($mask = 0; $mask < 16; ++$mask) {
        $sets[$mask] = [];
        foreach ($names as $i => $name) {
            if (($mask & (1 << $i)) !== 0) {
                $sets[$mask][] = $name;
            }
        }
    }

    foreach ($sets as $requiredMask => $required) {
        if ($requiredMask === 0) {
            continue;
        }
        $policy = new PermissionPolicy(
            array_map(static fn (string $name): FakePermission => new FakePermission($name), [...$required, $required[0]]),
            $mode,
        );
        foreach ($sets as $heldMask => $held) {
            $result = $policy->enforce(new FakeRole('reader', $held), $this->context);
            $allowed = $mode === ContainsMode::ALL
                ? ($heldMask & $requiredMask) === $requiredMask
                : ($heldMask & $requiredMask) !== 0;
            if ($allowed) {
                expect($result)->toBeTrue();
                continue;
            }

            $missing = $mode === ContainsMode::ANY
                ? $required
                : array_values(array_filter($required, static fn (string $name): bool => !in_array($name, $held, true)));
            expect($result)->toBeInstanceOf(DenyReason::class)
                ->and($result->value)->toBe(($mode === ContainsMode::ALL
                    ? 'Missing required permissions: '
                    : 'Requires at least one of permissions: ') . implode(', ', $missing));
        }
    }
})->with([ContainsMode::ANY, ContainsMode::ALL]);

/** Test source that suspends after yielding its first permission. */
final class SuspendingPolicyPermissionSource implements PermissionCollectionInterface
{
    public int $reads = 0;

    public function __construct(
        private readonly string $first,
        private readonly string $second,
        private readonly ?Throwable $failure = null,
    ) {}

    public function getIterator(): Traversable
    {
        ++$this->reads;
        yield $this->first => new FakePermission($this->first);
        Fiber::suspend('paused');
        if ($this->failure !== null) {
            throw $this->failure;
        }
        yield $this->second => new FakePermission($this->second);
    }

    public function count(): int { return 2; }
    public function toArray(): array { return iterator_to_array($this); }

    public function contains(
        PermissionInterface|PermissionCollectionInterface|string $permission,
        ContainsMode $mode = ContainsMode::ANY,
    ): bool {
        return (new PermissionCollection($this))->contains($permission, $mode);
    }
}

it('keeps matches local to each concurrent evaluation and discards partial matches after failure', function (ContainsMode $mode): void {
    $policy = new PermissionPolicy([new FakePermission('read'), new FakePermission('write')], $mode);
    $makeActor = static fn (PermissionCollectionInterface $permissions): PermissionAwareInterface =>
        new readonly class($permissions) implements PermissionAwareInterface {
            public function __construct(public PermissionCollectionInterface $permissions) {}
        };
    $allowed = new SuspendingPolicyPermissionSource('read', 'write');
    $denied = new SuspendingPolicyPermissionSource('other', 'unrelated');
    $empty = $makeActor(new PermissionCollection());
    $context = $this->context;
    $first = new Fiber(static fn () => $policy->enforce($makeActor($allowed), $context));
    $second = new Fiber(static fn () => $policy->enforce($makeActor($denied), $context));

    expect($first->start())->toBe('paused')
        ->and($second->start())->toBe('paused')
        ->and($policy->enforce($empty, $context))->toBeInstanceOf(DenyReason::class);
    $second->resume();
    $first->resume();
    expect($second->getReturn())->toBeInstanceOf(DenyReason::class)
        ->and($first->getReturn())->toBeTrue()
        ->and($allowed->reads)->toBe(1)
        ->and($denied->reads)->toBe(1)
        ->and($policy->enforce($empty, $context))->toBeInstanceOf(DenyReason::class);

    $failure = new RuntimeException('external permission source failed');
    $broken = $makeActor(new SuspendingPolicyPermissionSource('read', 'write', $failure));
    $third = new Fiber(static fn () => $policy->enforce($broken, $context));
    expect($third->start())->toBe('paused');
    try {
        $third->resume();
        test()->fail('Even a partial ANY match must not hide a source failure.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure);
    }
    expect($policy->enforce($empty, $context))->toBeInstanceOf(DenyReason::class);
})->with([ContainsMode::ANY, ContainsMode::ALL]);


it('validates every built-in permission source even after a decisive match', function (ContainsMode $mode): void {
    $policy = new PermissionPolicy([new FakePermission('read'), new FakePermission('write')], $mode);
    $first = new FakeRole('first', ['read', 'write']);
    $permission = new class implements PermissionInterface {
        public string $name = 'other';
        public int $reads = 0;
        public function getName(): string
        {
            ++$this->reads;

            return $this->name;
        }
    };
    $held = new PermissionCollection([$permission]);
    $second = new readonly class($held) implements RoleInterface {
        public string $name;
        public function __construct(public PermissionCollectionInterface $permissions)
        {
            $this->name = 'second';
        }
    };
    $roles = new RoleCollection([$first, $second]);

    expect($policy->enforce($roles, $this->context))->toBeTrue()
        ->and($permission->reads)->toBe(2);

    $permission->name = 'renamed';

    expect(fn () => $policy->enforce($roles, $this->context))
        ->toThrow(InvalidPermissionCollectionException::class)
        ->and($permission->reads)->toBe(3)
        ->and($policy->enforce(new RoleCollection(), $this->context))
        ->toBeInstanceOf(DenyReason::class);
})->with([ContainsMode::ANY, ContainsMode::ALL]);

it('validates later entries within one built-in collection before accepting an ANY match', function (): void {
    $permission = new class implements PermissionInterface {
        public string $name = 'other';
        public function getName(): string { return $this->name; }
    };
    $held = new PermissionCollection([new FakePermission('read'), $permission]);
    $actor = new readonly class($held) implements PermissionAwareInterface {
        public function __construct(public PermissionCollectionInterface $permissions) {}
    };
    $policy = new PermissionPolicy(new FakePermission('read'), ContainsMode::ANY);
    $permission->name = 'renamed';

    expect(fn () => $policy->enforce($actor, $this->context))
        ->toThrow(InvalidPermissionCollectionException::class);

    $held->remove('other');
    expect($policy->enforce($actor, $this->context))->toBeTrue();
});

it('propagates a name-read failure from a custom source following a successful built-in source', function (ContainsMode $mode): void {
    $failure = new RuntimeException('permission name unavailable');
    $broken = new class($failure) implements PermissionInterface {
        public function __construct(private readonly RuntimeException $failure) {}
        public function getName(): string { throw $this->failure; }
    };
    $source = new readonly class($broken) implements PermissionCollectionInterface {
        public function __construct(private PermissionInterface $broken) {}
        public function getIterator(): Traversable
        {
            yield new FakePermission('other');
            yield $this->broken;
        }
        public function count(): int { return 2; }
        public function toArray(): array { return iterator_to_array($this); }
        public function contains(PermissionInterface|PermissionCollectionInterface|string $permission, ContainsMode $mode = ContainsMode::ANY): bool
        {
            return (new PermissionCollection($this))->contains($permission, $mode);
        }
    };
    $first = new FakeRole('first', ['read', 'write']);
    $second = new readonly class($source) implements RoleInterface {
        public string $name;
        public function __construct(public PermissionCollectionInterface $permissions)
        {
            $this->name = 'second';
        }
    };
    $policy = new PermissionPolicy([new FakePermission('read'), new FakePermission('write')], $mode);

    try {
        $policy->enforce(new RoleCollection([$first, $second]), $this->context);
        test()->fail('A previous match must not hide a subsequent name-read failure.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure);
    }

    expect($policy->enforce(new RoleCollection(), $this->context))->toBeInstanceOf(DenyReason::class);
})->with([ContainsMode::ANY, ContainsMode::ALL]);
