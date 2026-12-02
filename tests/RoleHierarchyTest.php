<?php

declare(strict_types=1);

use Componenta\Policy\Actor\CallbackRoleHierarchy;
use Componenta\Policy\Actor\GraphRoleHierarchy;
use Componenta\Policy\Actor\RankRoleHierarchy;
use Componenta\Policy\Actor\RoleHierarchyInterface;
use Componenta\Policy\Actor\RoleInterface;
use Componenta\Policy\Exception\CallbackRoleHierarchyException;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;

final readonly class StrategyTestRole implements RoleInterface
{
    public PermissionCollectionInterface $permissions;

    public function __construct(public string $name)
    {
        $this->permissions = new PermissionCollection();
    }
}

it('compares configured integer ranks strictly without overflow and denies unknown roles', function (): void {
    $hierarchy = new RankRoleHierarchy([
        'admin' => PHP_INT_MAX, 'peer' => PHP_INT_MAX, 'reader' => PHP_INT_MIN,
        '1' => 10, '01' => 20, 'zero' => 0,
    ]);
    foreach ([
        ['admin', 'reader', true], ['reader', 'admin', false],
        ['admin', 'peer', false], ['admin', 'admin', false],
        ['01', '1', true], ['1', '01', false], ['zero', 'reader', true],
        ['admin', 'unknown', false], ['unknown', 'reader', false], ['x', 'y', false],
    ] as [$actor, $target, $expected]) {
        expect($hierarchy->outranks(new StrategyTestRole($actor), new StrategyTestRole($target)))->toBe($expected);
    }
    expect((new RankRoleHierarchy([]))->outranks(new StrategyTestRole('a'), new StrategyTestRole('b')))->toBeFalse();
});

it('validates every rank and snapshots referenced inputs', function (): void {
    foreach ([null, false, 1.0, '10', [], new stdClass()] as $invalid) {
        expect(fn () => new RankRoleHierarchy(['admin' => 10, 'bad' => $invalid]))
            ->toThrow(InvalidPolicyConfigurationException::class);
    }
    $rank = 1;
    $hierarchy = new RankRoleHierarchy(['admin' => &$rank, 'reader' => 2]);
    $rank = 100;
    expect($hierarchy->outranks(new StrategyTestRole('admin'), new StrategyTestRole('reader')))->toBeFalse();
});

it('checks transitive graph superiority without inventing relationships between branches', function (): void {
    $hierarchy = new GraphRoleHierarchy([
        'admin' => ['editor', 'auditor', 'editor'],
        'editor' => ['reader'], 'auditor' => ['reader'], 'isolated' => [],
        '01' => ['1'], '1' => ['-1'],
    ]);
    foreach ([
        ['admin', 'reader', true], ['admin', 'editor', true], ['reader', 'admin', false],
        ['editor', 'auditor', false], ['auditor', 'editor', false], ['reader', 'reader', false],
        ['admin', 'isolated', false], ['admin', 'missing', false], ['missing', 'reader', false],
        ['01', '-1', true], ['1', '01', false], ['1', '-1', true],
    ] as [$actor, $target, $expected]) {
        expect($hierarchy->outranks(new StrategyTestRole($actor), new StrategyTestRole($target)))->toBe($expected);
    }
    expect((new GraphRoleHierarchy([]))->outranks(new StrategyTestRole('a'), new StrategyTestRole('b')))->toBeFalse();
});

it('identifies the configured role whose inferior roles are malformed', function (): void {
    foreach ([null, 'reader', ['target' => 'reader']] as $invalid) {
        expect(fn () => new GraphRoleHierarchy(['editor' => $invalid]))
            ->toThrow(InvalidPolicyConfigurationException::class, 'Inferior roles for "editor" must be a list of role names.');
    }

    foreach ([1, null] as $invalid) {
        expect(fn () => new GraphRoleHierarchy(['editor' => [$invalid]]))
            ->toThrow(InvalidPolicyConfigurationException::class, 'Inferior role of "editor" must be a string');
    }
});

it('rejects cycles even in unrelated components', function (): void {
    foreach ([
        ['a' => ['a']], ['a' => ['b'], 'b' => ['a']],
        ['admin' => ['reader'], 'x' => ['y'], 'y' => ['z'], 'z' => ['x']],
    ] as $invalid) {
        expect(fn () => new GraphRoleHierarchy($invalid))->toThrow(InvalidPolicyConfigurationException::class);
    }
});

it('snapshots graph edges and does not depend on later changes to caller-owned references', function (): void {
    $target = 'reader';
    $children = [&$target];
    $hierarchy = new GraphRoleHierarchy(['admin' => &$children]);
    $target = 'owner';
    $children[] = 'auditor';
    expect($hierarchy->outranks(new StrategyTestRole('admin'), new StrategyTestRole('reader')))->toBeTrue()
        ->and($hierarchy->outranks(new StrategyTestRole('admin'), new StrategyTestRole('owner')))->toBeFalse()
        ->and($hierarchy->outranks(new StrategyTestRole('admin'), new StrategyTestRole('auditor')))->toBeFalse();
});

it('handles deep acyclic graphs without recursive traversal', function (): void {
    $edges = [];
    for ($i = 0; $i < 4096; ++$i) {
        $edges['r' . $i] = ['r' . ($i + 1)];
    }
    $hierarchy = new GraphRoleHierarchy($edges);
    expect($hierarchy->outranks(new StrategyTestRole('r0'), new StrategyTestRole('r4096')))->toBeTrue()
        ->and($hierarchy->outranks(new StrategyTestRole('r4096'), new StrategyTestRole('r0')))->toBeFalse();
    $edges['r4096'] = ['r0'];
    expect(fn () => new GraphRoleHierarchy($edges))->toThrow(InvalidPolicyConfigurationException::class);
});

it('matches an independent transitive closure oracle on deterministic random DAGs', function (): void {
    $random = new Random\Randomizer(new Random\Engine\Mt19937(1837));
    $size = 9;
    for ($trial = 0; $trial < 40; ++$trial) {
        $names = $random->shuffleArray(array_map(static fn (int $i): string => 'r' . $i, range(0, $size - 1)));
        $edges = array_fill_keys($names, []);
        $reachable = array_fill(0, $size, array_fill(0, $size, false));
        for ($i = 0; $i < $size; ++$i) {
            for ($j = $i + 1; $j < $size; ++$j) {
                if ($random->getInt(0, 3) === 0) {
                    $edges[$names[$i]][] = $names[$j];
                    $reachable[$i][$j] = true;
                }
            }
        }
        // Floyd-Warshall oracle, independent of production DFS and topological sorting.
        for ($k = 0; $k < $size; ++$k) {
            for ($i = 0; $i < $size; ++$i) {
                for ($j = 0; $j < $size; ++$j) {
                    $reachable[$i][$j] = $reachable[$i][$j] || ($reachable[$i][$k] && $reachable[$k][$j]);
                }
            }
        }
        $hierarchy = new GraphRoleHierarchy(array_reverse($edges, true));
        $roles = array_map(static fn (string $name): StrategyTestRole => new StrategyTestRole($name), $names);
        foreach ($roles as $i => $actor) {
            foreach ($roles as $j => $target) {
                expect($hierarchy->outranks($actor, $target))->toBe($reachable[$i][$j]);
            }
        }
    }
});

it('passes the original roles to the callback, reads current state and never grants equal names', function (): void {
    $actor = new StrategyTestRole('admin');
    $target = new StrategyTestRole('reader');
    $allowed = true;
    $calls = [];
    $hierarchy = new CallbackRoleHierarchy(static function (RoleInterface $a, RoleInterface $b) use (&$allowed, &$calls): bool {
        $calls[] = [$a, $b];
        return $allowed;
    });
    expect($hierarchy->outranks($actor, $target))->toBeTrue();
    $allowed = false;
    expect($hierarchy->outranks($actor, $target))->toBeFalse();
    $allowed = true;
    expect($hierarchy->outranks($actor, $actor))->toBeFalse()
        ->and($hierarchy->outranks($actor, new StrategyTestRole('admin')))->toBeFalse()
        ->and($calls)->toBe([[$actor, $target], [$actor, $target]]);
});

it('rejects non-boolean callback results rather than coercing them to grants', function (): void {
    foreach ([1, 0, 'false', '', null, [], new stdClass()] as $invalid) {
        $hierarchy = new CallbackRoleHierarchy(static fn () => $invalid);
        expect(fn () => $hierarchy->outranks(new StrategyTestRole('a'), new StrategyTestRole('b')))
            ->toThrow(CallbackRoleHierarchyException::class);
    }
});

it('preserves policy errors and retains foreign exceptions as the callback failure cause', function (): void {
    $actor = new StrategyTestRole('a');
    $target = new StrategyTestRole('b');
    $foreign = new RuntimeException('external source unavailable');
    $hierarchy = new CallbackRoleHierarchy(static fn () => throw $foreign);
    try {
        $hierarchy->outranks($actor, $target);
        throw new LogicException('Expected callback failure.');
    } catch (CallbackRoleHierarchyException $exception) {
        expect($exception->getPrevious())->toBe($foreign);
    }
    $domain = new InvalidPolicyConfigurationException('invalid source');
    $hierarchy = new CallbackRoleHierarchy(static fn () => throw $domain);
    try {
        $hierarchy->outranks($actor, $target);
        throw new LogicException('Expected original domain failure.');
    } catch (InvalidPolicyConfigurationException $exception) {
        expect($exception)->toBe($domain);
    }
});

it('exposes substitutable strategies for arbitrary ordinary role implementations', function (): void {
    $strategies = [
        new CallbackRoleHierarchy(static fn (RoleInterface $a, RoleInterface $b): bool => $a->name === 'admin' && $b->name === 'reader'),
        new RankRoleHierarchy(['admin' => 2, 'reader' => 1]),
        new GraphRoleHierarchy(['admin' => ['reader']]),
    ];
    foreach ($strategies as $hierarchy) {
        expect($hierarchy)->toBeInstanceOf(RoleHierarchyInterface::class)
            ->and($hierarchy->outranks(new StrategyTestRole('admin'), new StrategyTestRole('reader')))->toBeTrue()
            ->and($hierarchy->outranks(new StrategyTestRole('reader'), new StrategyTestRole('admin')))->toBeFalse()
            ->and($hierarchy->outranks(new StrategyTestRole('admin'), new StrategyTestRole('admin')))->toBeFalse();
    }
});


it('never grants superiority over the same role instance even if its computed name changes between reads', function (): void {
    $strategies = [
        new RankRoleHierarchy(['admin' => 2, 'reader' => 1]),
        new GraphRoleHierarchy(['admin' => ['reader']]),
        new CallbackRoleHierarchy(static fn () => true),
    ];

    foreach ($strategies as $hierarchy) {
        $role = new class implements RoleInterface {
            public int $reads = 0;
            public string $name {
                get => ++$this->reads === 1 ? 'admin' : 'reader';
            }
            public PermissionCollectionInterface $permissions;

            public function __construct()
            {
                $this->permissions = new PermissionCollection();
            }
        };

        expect($hierarchy->outranks($role, $role))->toBeFalse()
            ->and($role->reads)->toBe(0);
        // Direct roles are valid inputs to HierarchyPolicy as well.
        expect((new \Componenta\Policy\Policies\HierarchyPolicy($hierarchy))->enforce(
            $role,
            new \Componenta\Policy\Context\Context(['target' => $role]),
        ))->toBeInstanceOf(\Componenta\Policy\Exception\DenyReason::class);
    }
});

it('rejects every cyclic graph on three vertices and matches independent reachability for every acyclic graph', function (): void {
    $names = ['1', '01', '-1'];
    $roles = array_map(static fn (string $name): StrategyTestRole => new StrategyTestRole($name), $names);

    // All 2^9 directed graphs, including self-loops.
    for ($mask = 0; $mask < 512; ++$mask) {
        $edges = array_fill_keys($names, []);
        $reachable = array_fill(0, 3, array_fill(0, 3, false));

        for ($i = 0; $i < 3; ++$i) {
            for ($j = 0; $j < 3; ++$j) {
                if (($mask & (1 << ($i * 3 + $j))) !== 0) {
                    $edges[$names[$i]][] = $names[$j];
                    $reachable[$i][$j] = true;
                }
            }
        }

        for ($k = 0; $k < 3; ++$k) {
            for ($i = 0; $i < 3; ++$i) {
                for ($j = 0; $j < 3; ++$j) {
                    $reachable[$i][$j] = $reachable[$i][$j] || ($reachable[$i][$k] && $reachable[$k][$j]);
                }
            }
        }

        if ($reachable[0][0] || $reachable[1][1] || $reachable[2][2]) {
            expect(fn () => new GraphRoleHierarchy($edges))->toThrow(InvalidPolicyConfigurationException::class);
            continue;
        }

        $hierarchy = new GraphRoleHierarchy($edges);
        foreach ($roles as $i => $actor) {
            foreach ($roles as $j => $target) {
                expect($hierarchy->outranks($actor, $target))->toBe($reachable[$i][$j]);
            }
        }
    }
});

it('reports a narrowed callback parameter as an evaluation error with its native cause', function (): void {
    $hierarchy = new CallbackRoleHierarchy(
        static fn (StrategyTestRole $actor, StrategyTestRole $target): bool => true,
    );
    $other = new class implements RoleInterface {
        public string $name = 'other';
        public PermissionCollectionInterface $permissions;
        public function __construct() { $this->permissions = new PermissionCollection(); }
    };

    try {
        $hierarchy->outranks($other, new StrategyTestRole('reader'));
        test()->fail('The incompatible callback signature must not authorize.');
    } catch (CallbackRoleHierarchyException $exception) {
        expect($exception->getPrevious())->toBeInstanceOf(TypeError::class);
    }
});
