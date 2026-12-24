<?php

declare(strict_types=1);

use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\RecordingPolicy;
use Psr\Container\ContainerInterface;
use Symfony\Component\Process\Process;

it('returns null when the action is not mapped', function () {
    $provider = new ArrayPolicyProvider(new FakeContainer(), []);

    expect($provider->provideFor('unknown'))->toBeNull();
});

it('returns a pre-instantiated policy as-is', function () {
    $policy = RecordingPolicy::allow();
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => $policy]);

    expect($provider->provideFor('x'))->toBe($policy);
});

it('resolves a callable factory with the container and returns the produced policy', function () {
    $policy = RecordingPolicy::allow();
    $container = new FakeContainer();

    $seen = null;
    $factory = function (ContainerInterface $c) use ($policy, &$seen) {
        $seen = $c;

        return $policy;
    };

    $provider = new ArrayPolicyProvider($container, ['x' => $factory]);

    expect($provider->provideFor('x'))->toBe($policy)
        ->and($seen)->toBe($container);
});

it('evaluates the current factory result for every policy resolution', function () {
    $current = RecordingPolicy::allow();
    $factory = function () use (&$current): PolicyInterface { return $current; };
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => $factory]);
    $actor = new \stdClass();
    $context = new \Componenta\Policy\Context\Context();

    expect($provider->provideFor('x')->enforce($actor, $context))->toBeTrue();
    $current = RecordingPolicy::deny('Access changed');
    expect($provider->provideFor('x')->enforce($actor, $context))
        ->toEqual(new \Componenta\Policy\Exception\DenyReason('Access changed', RecordingPolicy::class));
});

it('propagates a factory failure after an earlier successful resolution', function () {
    $failure = new RuntimeException('Policy dependencies are unavailable.');
    $resolved = false;
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => function () use (&$resolved, $failure): PolicyInterface {
        if ($resolved) { throw $failure; }
        $resolved = true;
        return RecordingPolicy::allow();
    }]);
    expect($provider->provideFor('x')->enforce(new stdClass(), new \Componenta\Policy\Context\Context()))->toBeTrue();

    try {
        $provider->provideFor('x');
        $this->fail('The current factory failure must propagate.');
    } catch (RuntimeException $error) {
        expect($error)->toBe($failure);
    }
});

it('never falls through to another provider when a registered factory returns an invalid result', function (mixed $result): void {
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => static fn () => $result]);
    $fallback = new \Componenta\Policy\Tests\Fixture\FakeProvider(['x' => RecordingPolicy::allow()]);
    $enforcer = new \Componenta\Policy\PolicyEnforcer(
        new \Componenta\Policy\Provider\CompositePolicyProvider([$provider, $fallback]),
        behavior: \Componenta\Policy\MissingPolicyBehavior::ALLOW,
    );

    expect(fn () => $enforcer->can('x', new stdClass()))
        ->toThrow(UnexpectedValueException::class, 'must return');
    expect($fallback->calls)->toBe([]);
})->with([null, false, 'allow', new stdClass()]);

it('rejects a null registration instead of treating it as a missing action', function (): void {
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => null]);

    expect(fn () => $provider->provideFor('x'))->toThrow(InvalidArgumentException::class);
    expect($provider->provideFor('unknown'))->toBeNull();
});

it('keeps action registrations independent of caller references', function (): void {
    $denial = RecordingPolicy::deny();
    $registration = $denial;
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => &$registration]);

    $registration = RecordingPolicy::allow();

    expect($provider->provideFor('x'))->toBe($denial);
});

it('does not allow replacing a registered callable method through a referenced array slot', function (): void {
    $denial = RecordingPolicy::deny();
    $factory = new class ($denial) {
        public function __construct(private PolicyInterface $denial) {}
        public function deny(ContainerInterface $container): PolicyInterface
        {
            return $this->denial;
        }
        public function allow(ContainerInterface $container): PolicyInterface
        {
            return RecordingPolicy::allow();
        }
    };
    $method = 'deny';
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['x' => [$factory, &$method]]);

    $method = 'allow';

    expect($provider->provideFor('x'))->toBe($denial);
});


it('preserves every registration during autoload on first construction', function (): void {
    $script = <<<'PHP'
    use Componenta\Policy\Policies\Allow;
    use Componenta\Policy\Policies\Deny;
    use Componenta\Policy\Provider\ArrayPolicyProvider;
    use Componenta\Policy\Tests\Fixture\FakeContainer;

    require $argv[1];
    class_exists(ArrayPolicyProvider::class);
    $container = new FakeContainer();
    $factory = new class {
        public function deny(): Deny { return new Deny(); }
        public function allow(): Allow { return new Allow(); }
    };
    $method = 'deny';
    $policy = new Deny();
    $replacement = new Allow();
    spl_autoload_register(static function () use (&$method, &$policy, $replacement): void {
        $method = 'allow';
        $policy = $replacement;
    }, prepend: true);

    $provider = new ArrayPolicyProvider($container, ['edit' => [$factory, &$method], 'publish' => &$policy]);
    if ($method !== 'allow' || $policy !== $replacement) {
        throw new LogicException('Expected the autoloader to change the original registrations.');
    }
    echo $provider->provideFor('edit')::class, ' ', $provider->provideFor('publish')::class;
    PHP;

    $process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__) . '/bootstrap.php']);
    $process->mustRun();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toBe(Deny::class . ' ' . Deny::class);
});

it('rejects non-representable action identifiers at registration and resolution', function (string $action): void {
    $policy = RecordingPolicy::allow();
    $container = new FakeContainer();

    expect(fn () => new ArrayPolicyProvider($container, [$action => $policy]))
        ->toThrow(\Componenta\Policy\Exception\InvalidActionIdException::class)
        ->and(fn () => (new ArrayPolicyProvider($container))->provideFor($action))
        ->toThrow(\Componenta\Policy\Exception\InvalidActionIdException::class);
})->with(['', '0', '42', '-1']);

it('retains numeric-looking strings that are valid map keys', function (): void {
    $policy = RecordingPolicy::allow();
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['042' => $policy, '+42' => $policy]);
    expect($provider->provideFor('042'))->toBe($policy)
        ->and($provider->provideFor('+42'))->toBe($policy);
});
