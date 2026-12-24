<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\DI\FactoryInterface;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\ConfigKey;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Context\ContextFactory;
use Componenta\Policy\Context\ContextFactoryInterface;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\AccessDenied;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidActionIdException;
use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Exception\InvalidPolicyFactoryResultException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\Policies\CallbackPolicy;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyEnforcerFactory;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\PolicyProviderFactory;
use Componenta\Policy\PolicyProviderInterface;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeFactory;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/** Observes requests at the external PSR container boundary. */
final class PolicyFactoryTrackingContainer implements ContainerInterface
{
    public array $requests = [];

    private readonly FakeContainer $container;

    public function __construct(array $services = [])
    {
        $this->container = new FakeContainer($services);
    }

    public function get(string $id): mixed
    {
        $this->requests[] = $id;
        $value = $this->container->get($id);
        if ($value instanceof Throwable) {
            throw $value;
        }

        return $value;
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }
}

final class PolicyFactoryGate
{
    public bool $open = false;
    public array $containers = [];
}

final class PolicyFactoryCallable
{
    public function __invoke(ContainerInterface $container): PolicyInterface
    {
        return self::create($container);
    }

    public static function create(ContainerInterface $container): PolicyInterface
    {
        if (!$container instanceof ContainerValue) {
            return new Deny('configuration-aware container missing');
        }
        $gate = $container->get(PolicyFactoryGate::class);
        $gate->containers[] = $container;

        return $gate->open ? new Allow() : new Deny($container->config->get('closed_message'));
    }
}

final class PolicyFactoryDualPolicy implements PolicyInterface
{
    public int $factoryCalls = 0;

    public function __invoke(ContainerInterface $container): PolicyInterface
    {
        ++$this->factoryCalls;

        return new Allow();
    }

    public function enforce(object $actor, ContextInterface $context): DenyReason
    {
        return new DenyReason('registered policy denies', self::class);
    }
}

/** A custom provider that records the actual action IDs resolved. */
class PolicyFactoryFirstProvider implements PolicyProviderInterface
{
    public array $calls = [];

    public function __construct(private array $policies) {}

    public function provideFor(string $actionId): ?PolicyInterface
    {
        $this->calls[] = $actionId;

        return $this->policies[$actionId] ?? null;
    }
}

final class PolicyFactorySecondProvider extends PolicyFactoryFirstProvider {}

#[Policy(Deny::class, ['reason' => 'attribute restriction'])]
final class PolicyFactoryAttributeAction {}

it('keeps configuration-aware callable registrations lazy and re-evaluates their current state', function (string $kind): void {
    $gate = new PolicyFactoryGate();
    $callable = match ($kind) {
        'closure' => static fn (ContainerInterface $container): PolicyInterface => PolicyFactoryCallable::create($container),
        'invokable' => new PolicyFactoryCallable(),
        'method array' => [PolicyFactoryCallable::class, 'create'],
        'method string' => PolicyFactoryCallable::class . '::create',
    };
    $services = new PolicyFactoryTrackingContainer([
        FactoryInterface::class => new FakeFactory(),
        PolicyFactoryGate::class => $gate,
    ]);
    $config = new Config([
        'closed_message' => 'closed by configuration',
        ConfigKey::POLICY => [ConfigKey::POLICIES => ['edit' => $callable]],
    ], new Environment([]));
    $value = new ContainerValue($services, $config);
    $provider = (new PolicyProviderFactory())($value);
    $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);
    $actor = new stdClass();

    expect($gate->containers)->toBe([])
        ->and($enforcer->can('unmapped', $actor))->toBeTrue()
        ->and($gate->containers)->toBe([]);

    $denied = $enforcer->check('edit', $actor);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->value)->toBe('closed by configuration');
    $gate->open = true;
    expect($enforcer->can('edit', $actor))->toBeTrue();
    $gate->open = false;
    expect($enforcer->can('edit', $actor))->toBeFalse()
        ->and($gate->containers)->toBe([$value, $value, $value]);
})->with(['closure', 'invokable', 'method array', 'method string']);

it('treats a configured policy object as a policy even when it is also callable', function (): void {
    $registered = new PolicyFactoryDualPolicy();
    $provider = (new PolicyProviderFactory())(new ContainerValue(
        new FakeContainer([FactoryInterface::class => new FakeFactory()]),
        new Config([ConfigKey::POLICY => [ConfigKey::POLICIES => ['edit' => $registered]]], new Environment([])),
    ));
    $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);

    expect($provider->provideFor('edit'))->toBe($registered)
        ->and($enforcer->can('edit', new stdClass()))->toBeFalse()
        ->and($registered->factoryCalls)->toBe(0);
});

it('respects multiple configured providers in order without losing map precedence or attribute fallback', function (): void {
    $mapped = new Deny('map restriction');
    $firstPolicy = new Deny('first restriction');
    $secondPolicy = new Allow();
    $first = new PolicyFactoryFirstProvider(['shared' => $firstPolicy, 'mapped' => new Allow()]);
    $second = new PolicyFactorySecondProvider(['shared' => new Allow(), 'second' => $secondPolicy]);
    $provider = (new PolicyProviderFactory())(new ContainerValue(
        new FakeContainer([
            FactoryInterface::class => new FakeFactory(),
            PolicyFactoryFirstProvider::class => $first,
            PolicyFactorySecondProvider::class => $second,
        ]),
        new Config([ConfigKey::POLICY => [
            ConfigKey::POLICIES => ['mapped' => $mapped],
            ConfigKey::PROVIDERS => [PolicyFactoryFirstProvider::class, PolicyFactorySecondProvider::class],
        ]], new Environment([])),
    ));

    expect($provider->provideFor('mapped'))->toBe($mapped)
        ->and($first->calls)->toBe([])
        ->and($second->calls)->toBe([])
        ->and($provider->provideFor('shared'))->toBe($firstPolicy)
        ->and($second->calls)->toBe([])
        ->and($provider->provideFor('second'))->toBe($secondPolicy);

    $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);
    $denied = $enforcer->check(PolicyFactoryAttributeAction::class, new stdClass());
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->value)->toBe('attribute restriction')
        ->and($first->calls)->toBe(['shared', 'second', PolicyFactoryAttributeAction::class])
        ->and($second->calls)->toBe(['second', PolicyFactoryAttributeAction::class]);
});

it('rejects malformed configuration before resolving any container service', function (string $factoryClass, array $data, string $exceptionClass): void {
    $services = new PolicyFactoryTrackingContainer();
    $container = new ContainerValue($services, new Config($data, new Environment([])));
    expect(fn () => (new $factoryClass())($container))->toThrow($exceptionClass)
        ->and($services->requests)->toBe([]);
})->with([
    'provider root null' => [PolicyProviderFactory::class, [ConfigKey::POLICY => null], InvalidPolicyConfigurationException::class],
    'enforcer root null' => [PolicyEnforcerFactory::class, [ConfigKey::POLICY => null], InvalidPolicyConfigurationException::class],
    'null fallback' => [PolicyEnforcerFactory::class, [ConfigKey::POLICY => [ConfigKey::MISSING_POLICY_BEHAVIOR => null]], InvalidPolicyConfigurationException::class],
    'invalid fallback' => [PolicyEnforcerFactory::class, [ConfigKey::POLICY => [ConfigKey::MISSING_POLICY_BEHAVIOR => 'allow']], InvalidPolicyConfigurationException::class],
    'null policy map' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::POLICIES => null]], InvalidPolicyConfigurationException::class],
    'scalar policy map' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::POLICIES => 'edit']], InvalidPolicyConfigurationException::class],
    'invalid registered value' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::POLICIES => ['edit' => null]]], InvalidPolicyConfigurationException::class],
    'numeric action key' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::POLICIES => [1 => new Allow()]]], InvalidActionIdException::class],
    'invalid provider list' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::PROVIDERS => 'provider']], InvalidPolicyConfigurationException::class],
    'named provider key' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::PROVIDERS => ['edit' => PolicyFactoryFirstProvider::class]]], InvalidPolicyConfigurationException::class],
    'sparse provider list' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::PROVIDERS => [1 => PolicyFactoryFirstProvider::class]]], InvalidPolicyConfigurationException::class],
    'non-string provider' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::PROVIDERS => [new stdClass()]]], InvalidPolicyConfigurationException::class],
    'provider interface instead of implementation' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::PROVIDERS => [PolicyFactoryFirstProvider::class, PolicyProviderInterface::class]]], InvalidPolicyConfigurationException::class],
    'later invalid provider' => [PolicyProviderFactory::class, [ConfigKey::POLICY => [ConfigKey::PROVIDERS => [PolicyFactoryFirstProvider::class, stdClass::class]]], InvalidPolicyConfigurationException::class],
]);

it('preserves typed service lookup errors at every factory boundary', function (string $serviceId, string $mode): void {
    $failure = new RuntimeException('external container failure');
    $entries = [
        FactoryInterface::class => new FakeFactory(),
        PolicyProviderInterface::class => new ArrayPolicyProvider(new FakeContainer()),
        ContextFactoryInterface::class => new ContextFactory(),
        PolicyFactoryFirstProvider::class => new PolicyFactoryFirstProvider([]),
    ];
    if ($mode === 'missing') {
        unset($entries[$serviceId]);
    } else {
        $entries[$serviceId] = $mode === 'wrong type' ? new stdClass() : $failure;
    }
    $services = new PolicyFactoryTrackingContainer($entries);
    $isEnforcer = in_array($serviceId, [PolicyProviderInterface::class, ContextFactoryInterface::class], true);
    $factory = $isEnforcer ? new PolicyEnforcerFactory() : new PolicyProviderFactory();
    $section = [ConfigKey::MISSING_POLICY_BEHAVIOR => MissingPolicyBehavior::ALLOW];
    if ($serviceId === PolicyFactoryFirstProvider::class) {
        $section[ConfigKey::PROVIDERS] = [PolicyFactoryFirstProvider::class];
    }
    $container = new ContainerValue($services, new Config([ConfigKey::POLICY => $section], new Environment([])));

    if ($mode === 'wrong type') {
        expect(fn () => $factory($container))->toThrow(InvalidContainerValueException::class, $serviceId);
    } elseif ($mode === 'missing') {
        try {
            $factory($container);
            test()->fail('Expected the missing service lookup to fail.');
        } catch (NotFoundExceptionInterface $exception) {
            expect($exception->getMessage())->toContain($serviceId);
        }
    } else {
        try {
            $factory($container);
            test()->fail('A failed service lookup must not yield an authorization service.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
    }
    expect($services->requests)->toBe($serviceId === ContextFactoryInterface::class
        ? [PolicyProviderInterface::class, ContextFactoryInterface::class]
        : [$serviceId]);
})->with([
    [PolicyProviderInterface::class, 'wrong type'], [PolicyProviderInterface::class, 'failure'], [PolicyProviderInterface::class, 'missing'],
    [ContextFactoryInterface::class, 'wrong type'], [ContextFactoryInterface::class, 'failure'], [ContextFactoryInterface::class, 'missing'],
    [FactoryInterface::class, 'wrong type'], [FactoryInterface::class, 'failure'], [FactoryInterface::class, 'missing'],
    [PolicyFactoryFirstProvider::class, 'wrong type'], [PolicyFactoryFirstProvider::class, 'failure'], [PolicyFactoryFirstProvider::class, 'missing'],
]);

it('assembles the enforcer with both configured collaborators and its explicit fallback', function (MissingPolicyBehavior $behavior, bool $missingAllowed): void {
    $policy = new CallbackPolicy(static fn (object $actor, ContextInterface $context): true|DenyReason =>
        $context->getAttribute('stamp') === 'edit' ? true : new DenyReason('untrusted context')
    );
    $contextFactory = new class implements ContextFactoryInterface {
        public function create(string $actionId, array $attributes = []): ContextInterface
        {
            return new Context(array_replace($attributes, ['stamp' => $actionId]));
        }
    };
    $provider = new ArrayPolicyProvider(new FakeContainer(), ['edit' => $policy, 'protected' => new Deny('protected')]);
    $services = new FakeContainer([
        PolicyProviderInterface::class => $provider,
        ContextFactoryInterface::class => $contextFactory,
    ]);
    $enforcer = (new PolicyEnforcerFactory())(new ContainerValue($services, new Config([
        ConfigKey::POLICY => [ConfigKey::MISSING_POLICY_BEHAVIOR => $behavior],
    ], new Environment([]))));
    $actor = new stdClass();

    expect($enforcer->can('edit', $actor))->toBeTrue()
        ->and($enforcer->can('edit', $actor, new Context()))->toBeFalse()
        ->and($enforcer->can('protected', $actor))->toBeFalse()
        ->and($enforcer->can('unmapped', $actor))->toBe($missingAllowed);
})->with([[MissingPolicyBehavior::ALLOW, true], [MissingPolicyBehavior::DENY, false]]);

it('passes exact attribute arguments to the configured DI factory and preserves its failures without falling back', function (): void {
    $factory = new class implements FactoryInterface {
        public array $calls = [];
        public ?object $result = null;
        public ?RuntimeException $failure = null;

        public function make(string $entry, array $params = []): object
        {
            $this->calls[] = [$entry, $params];
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return $this->result ?? new $entry(...$params);
        }
    };
    $provider = (new PolicyProviderFactory())(new ContainerValue(
        new FakeContainer([FactoryInterface::class => $factory]),
        new Config([], new Environment([])),
    ));
    $enforcer = new PolicyEnforcer($provider, behavior: MissingPolicyBehavior::ALLOW);
    $action = PolicyFactoryAttributeAction::class;
    $actor = new stdClass();

    expect($factory->calls)->toBe([]);
    $denied = $enforcer->check($action, $actor);
    expect($denied)->toBeInstanceOf(AccessDenied::class)
        ->and($denied->reason->value)->toBe('attribute restriction');
    $factory->result = new stdClass();
    expect(fn () => $enforcer->can($action, $actor))->toThrow(InvalidPolicyFactoryResultException::class);
    $factory->result = null;
    $factory->failure = $failure = new RuntimeException('construction failed');
    try {
        $enforcer->can($action, $actor);
        test()->fail('Attribute construction failure must propagate.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure);
    }
    $factory->failure = null;
    expect($enforcer->can($action, $actor))->toBeFalse()
        ->and($factory->calls)->toBe(array_fill(0, 4, [Deny::class, ['reason' => 'attribute restriction']]));
});
