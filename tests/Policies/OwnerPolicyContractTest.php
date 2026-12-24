<?php

declare(strict_types=1);

use Componenta\Identity\IdentityInterface;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Exception\InvalidPolicyContextAttributeException;
use Componenta\Policy\Exception\MissingPolicyContextAttributeException;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\OwnableInterface;
use Componenta\Policy\Policies\OwnerPolicy;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Policy\Provider\AttributePolicyProvider;
use Componenta\Policy\Tests\Fixture\FakeContainer;
use Componenta\Policy\Tests\Fixture\FakeFactory;
use Componenta\Policy\Tests\Fixture\FakeIdentity;
use Componenta\Policy\Tests\Fixture\FakeOwnable;

#[OwnerPolicy]
final class OwnerProtectedAction
{
    #[OwnerPolicy]
    public function edit(): void {}
}

it('applies the owner attribute to both classes and methods', function (): void {
    $owner = new FakeIdentity(Uuid::fromString('12345678-9abc-7000-8000-000000000001'));
    $resource = [OwnerPolicy::ATTR_RESOURCE => new FakeOwnable($owner->uuid)];
    $enforcer = new PolicyEnforcer(new AttributePolicyProvider(new FakeFactory()));

    foreach ([OwnerProtectedAction::class, OwnerProtectedAction::class . '::edit'] as $action) {
        expect($enforcer->can($action, $owner, $resource))->toBeTrue()
            ->and($enforcer->can($action, new Guest(), $resource))->toBeFalse();
    }
});

/** A conforming UUID implementation that does not share the concrete Uuid class. */
final readonly class OwnershipUuidAdapter implements UuidInterface
{
    public function __construct(private Uuid $value) {}
    public function toString(): string { return $this->value->toString(); }
    public function __toString(): string { return $this->toString(); }
    public function equals(UuidInterface $other): bool { return $this->value->equals($other); }
}

it('authorizes by UUID value rather than object identity or concrete UUID class', function (bool $wrapActor, bool $wrapOwner): void {
    $text = '12345678-9abc-7000-8000-000000000001';
    $actorId = Uuid::fromString($text);
    $ownerId = Uuid::fromString($text);
    $actor = new FakeIdentity($wrapActor ? new OwnershipUuidAdapter($actorId) : $actorId);
    $resource = new FakeOwnable($wrapOwner ? new OwnershipUuidAdapter($ownerId) : $ownerId);
    $policy = new OwnerPolicy();
    $context = new Context([OwnerPolicy::ATTR_RESOURCE => $resource]);

    expect($actor->uuid === $resource->ownerId)->toBeFalse()
        ->and($policy->enforce($actor, $context))->toBeTrue()
        ->and($policy->enforce(new FakeIdentity(Uuid::fromString('12345678-9abc-7000-8000-000000000002')), $context))
        ->toBeInstanceOf(DenyReason::class);
})->with([[false, false], [true, false], [false, true], [true, true]]);

it('observes ownership transfer without retaining an earlier authorization decision', function (): void {
    $first = Uuid::fromString('12345678-9abc-7000-8000-000000000001');
    $second = Uuid::fromString('12345678-9abc-7000-8000-000000000002');
    $resource = new class($first) implements OwnableInterface {
        public function __construct(public UuidInterface $ownerId) {}
    };
    $policy = new OwnerPolicy();
    $context = new Context([OwnerPolicy::ATTR_RESOURCE => $resource]);
    $actor = new FakeIdentity($first);

    expect($policy->enforce($actor, $context))->toBeTrue();
    $resource->ownerId = $second;
    expect($policy->enforce($actor, $context))->toBeInstanceOf(DenyReason::class)
        ->and($policy->enforce(new FakeIdentity($second), $context))->toBeTrue();
    $resource->ownerId = $first;
    expect($policy->enforce($actor, $context))->toBeTrue();
});

it('distinguishes an absent resource from an explicitly invalid one before denying a guest', function (array $attributes, ?string $actualType): void {
    $policy = new OwnerPolicy();
    $context = new Context($attributes);

    if ($actualType === null) {
        try {
            $policy->enforce(new Guest(), $context);
            test()->fail('An absent resource must be reported as a context error.');
        } catch (MissingPolicyContextAttributeException|InvalidPolicyContextAttributeException $exception) {
            expect($exception)->toBeInstanceOf(MissingPolicyContextAttributeException::class)
                ->and($exception->attribute)->toBe('resource')
                ->and($exception->expectedType)->toBe(OwnableInterface::class);
        }
        return;
    }

    try {
        $policy->enforce(new Guest(), $context);
        test()->fail('Malformed context must not be hidden by the guest denial.');
    } catch (MissingPolicyContextAttributeException|InvalidPolicyContextAttributeException $exception) {
        expect($exception)->toBeInstanceOf(InvalidPolicyContextAttributeException::class)
            ->and($exception->attribute)->toBe('resource')
            ->and($exception->expectedType)->toBe(OwnableInterface::class)
            ->and($exception->actualType)->toBe($actualType);
    }
})->with([
    'absent' => [[], null],
    'explicit null' => [['resource' => null], 'null'],
    'scalar' => [['resource' => 42], 'int'],
    'unrelated object' => [['resource' => new stdClass()], stdClass::class],
]);

it('propagates ownership data and comparison failures through every enforcer flow', function (string $boundary): void {
    $uuid = Uuid::fromString('12345678-9abc-7000-8000-000000000001');
    $failure = new RuntimeException('ownership data unavailable');
    $actor = new FakeIdentity($uuid);
    $resource = new FakeOwnable($uuid);
    if ($boundary === 'actor') {
        $actor = new class($failure) implements IdentityInterface {
            public function __construct(private readonly RuntimeException $failure) {}
            public UuidInterface $uuid { get => throw $this->failure; }
        };
    } elseif ($boundary === 'resource') {
        $resource = new class($failure) implements OwnableInterface {
            public function __construct(private readonly RuntimeException $failure) {}
            public UuidInterface $ownerId { get => throw $this->failure; }
        };
    } else {
        $resource = new FakeOwnable(new readonly class($uuid, $failure) implements UuidInterface {
            public function __construct(private Uuid $uuid, private RuntimeException $failure) {}
            public function toString(): string { return $this->uuid->toString(); }
            public function __toString(): string { return $this->toString(); }
            public function equals(UuidInterface $other): bool { throw $this->failure; }
        });
    }
    $enforcer = new PolicyEnforcer(
        new ArrayPolicyProvider(new FakeContainer(), ['edit' => new OwnerPolicy()]),
        behavior: MissingPolicyBehavior::ALLOW,
    );
    $context = new Context(['resource' => $resource]);

    foreach (['check', 'can', 'enforce'] as $method) {
        try {
            $enforcer->{$method}('edit', $actor, $context);
            test()->fail('A failed ownership evaluation is neither a grant nor a denial.');
        } catch (RuntimeException $exception) {
            expect($exception)->toBe($failure);
        }
    }
})->with(['actor', 'resource', 'comparison']);
