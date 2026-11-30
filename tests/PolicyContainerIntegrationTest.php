<?php

declare(strict_types=1);

use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigKey as DependencyConfigKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Policy\Actor\ActorProviderInterface;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\ConfigKey;
use Componenta\Policy\ConfigProvider;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;

final class PolicyContainerGate
{
    public function __construct(public bool $open) {}
}

final readonly class PolicyContainerInjectedRule implements PolicyInterface
{
    public function __construct(private PolicyContainerGate $gate, private string $operation) {}

    public function enforce(object $actor, ContextInterface $context): true|DenyReason
    {
        return $this->gate->open && $context->getAttribute('operation') === $this->operation
            ? true : new DenyReason('Operation not permitted', self::class);
    }
}

#[Policy(PolicyContainerInjectedRule::class, ['operation' => 'publish'])]
final class PolicyContainerProtectedAction {}

#[Allow]
final class PolicyContainerMappedAction {}

it('assembles independent real DI containers from configuration contributions and observes current services', function (): void {
    $assemble = static function (PolicyContainerGate $gate, MissingPolicyBehavior $fallback): ContainerValue {
        $composition = (new ConfigFactory())->create(
            new Environment([]),
            new ConfigProvider(),
            static fn (): array => [
                ConfigKey::POLICY => [ConfigKey::POLICIES => [
                    'public' => new Allow(),
                    PolicyContainerMappedAction::class => new Deny('map overrides attribute'),
                ]],
                DependencyConfigKey::DEPENDENCIES => [DependencyConfigKey::SERVICES => [PolicyContainerGate::class => $gate]],
            ],
            static fn (): array => [ConfigKey::POLICY => [
                ConfigKey::MISSING_POLICY_BEHAVIOR => $fallback,
                ConfigKey::POLICIES => [
                    'service' => static fn (ContainerValue $services): PolicyInterface =>
                        $services->get(PolicyContainerGate::class)->open ? new Allow() : new Deny('gate closed'),
                ],
            ]],
        );

        return (new ContainerFactory())->create($composition->config, $composition->dependencies);
    };
    $firstGate = new PolicyContainerGate(true);
    $secondGate = new PolicyContainerGate(false);
    $first = $assemble($firstGate, MissingPolicyBehavior::ALLOW);
    $second = $assemble($secondGate, MissingPolicyBehavior::DENY);
    $firstEnforcer = $first->get(PolicyEnforcer::class, PolicyEnforcer::class);
    $secondEnforcer = $second->get(PolicyEnforcer::class, PolicyEnforcer::class);
    $actor = $first->get(ActorProviderInterface::class, ActorProviderInterface::class)->getActor();
    $action = PolicyContainerProtectedAction::class;

    expect($actor)->toBeInstanceOf(Guest::class)
        ->and($firstEnforcer->can('public', $actor))->toBeTrue()
        ->and($secondEnforcer->can('public', $actor))->toBeTrue()
        ->and($firstEnforcer->can('missing', $actor))->toBeTrue()
        ->and($secondEnforcer->can('missing', $actor))->toBeFalse()
        ->and($firstEnforcer->can(PolicyContainerMappedAction::class, $actor))->toBeFalse()
        ->and($secondEnforcer->can(PolicyContainerMappedAction::class, $actor))->toBeFalse()
        ->and($firstEnforcer->can('service', $actor))->toBeTrue()
        ->and($secondEnforcer->can('service', $actor))->toBeFalse()
        ->and($firstEnforcer->can($action, $actor, ['operation' => 'publish']))->toBeTrue()
        ->and($firstEnforcer->can($action, $actor, ['operation' => 'read']))->toBeFalse()
        ->and($secondEnforcer->can($action, $actor, ['operation' => 'publish']))->toBeFalse();

    $firstGate->open = false;
    $secondGate->open = true;
    expect($firstEnforcer->can('service', $actor))->toBeFalse()
        ->and($firstEnforcer->can($action, $actor, ['operation' => 'publish']))->toBeFalse()
        ->and($secondEnforcer->can('service', $actor))->toBeTrue()
        ->and($secondEnforcer->can($action, $actor, ['operation' => 'publish']))->toBeTrue();
});
