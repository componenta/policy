# Componenta Policy

[Русский](README.ru.md) · [Usage and API guide](docs/usage.md)

Authorization library for PHP applications. Define access rules using roles, permissions, ownership, role hierarchies or custom policies, and evaluate them through a single authorization entry point.

## Installation

```bash
composer require componenta/policy
```

This documentation describes the **4.x development line**, which requires PHP 8.5.13+, Componenta Config 4, DI 6 and Identity 1.1. The command above installs an available stable version. To install and test the working tree with its declared dependencies, follow the [development integration guide](docs/development.md).

## Quick start

A policy can be evaluated directly, without building a DI container:

```php
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Permission\PermissionInterface;
use Componenta\Policy\Policies\PermissionPolicy;

enum PostPermission: string implements PermissionInterface
{
    case EDIT = 'posts.edit';

    public function getName(): string
    {
        return $this->value;
    }
}

final readonly class User implements PermissionAwareInterface
{
    public function __construct(
        public PermissionCollectionInterface $permissions,
    ) {}
}

$user = new User(new PermissionCollection([PostPermission::EDIT]));
$policy = new PermissionPolicy(PostPermission::EDIT);

$result = $policy->enforce($user, new Context()); // true
```

A policy returns `true` when access is allowed or a `DenyReason` when access is denied. Invalid inputs and evaluation failures are exceptions, not authorization decisions.

For application-wide authorization, register policies by action ID or declare them with PHP attributes, then use `PolicyEnforcer`.

| Method | Result |
|---|---|
| `can($actionId, $actor, $context = [])` | `bool` |
| `check($actionId, $actor, $context = [])` | `true\|AccessDenied` |
| `enforce($actionId, $actor, $context = [])` | Completes on success; throws `AccessDeniedException` on denial |

An action without a policy is denied by default. Errors propagate in all three methods.

## Built-in policies

| Policy | Access rule |
|---|---|
| `RolePolicy` | Has any of the specified roles |
| `PermissionPolicy` | Has all or any required permissions |
| `OwnerPolicy` | Owns the resource in the context |
| `HierarchyPolicy` | One actor role strictly outranks every target role |
| `CallbackPolicy` | Satisfies a rule implemented as a closure |
| `AllOf`, `OneOf` | Satisfies every rule or at least one rule |
| `Allow`, `Deny` | Explicit allow or denial |

The library includes role and permission collections, rank-based and graph-based hierarchies, a callback hierarchy strategy, and providers that resolve or combine policies from maps and attributes.

### Callback policies

Pass a closure to `new CallbackPolicy($callback)` or use `#[CallbackPolicy(Rules::decide(...))]` on a class or method. Each attribute resolution creates a policy. Every evaluation calls the closure with the current actor and `ContextInterface`. No services are injected and decisions are never cached.

Return `true` to allow access or a `DenyReason` to deny it. Any other result, including `false`, raises `CallbackPolicyException`. Exceptions implementing `PolicyExceptionInterface` propagate unchanged. Other throwables are wrapped in `CallbackPolicyException` and are available through `getPrevious()`.

## Integration

Register `Componenta\Policy\ConfigProvider` in your application's configuration. It registers the enforcer, the default policy provider, the context factory and the anonymous actor provider.

Using the permission enum and policy import from the quick start, declare the rule as an attribute:

```php
#[PermissionPolicy(PostPermission::EDIT)]
final class EditPost {}
```

With the configured enforcer from the [DI example](docs/usage.md#configuration-and-di), `$enforcer->can(EditPost::class, $user)` checks this permission. Class and method policies are resolved separately; method lookups do not automatically include class policies.

## Documentation

- [Usage and API guide](docs/usage.md) — actors, policies, hierarchies, context, providers, configuration, errors and migration.
- [Development integration](docs/development.md) — dependency revisions, tests, coverage, mutation testing and benchmarks.

The application owns authentication and supplies a trusted actor and context. Policy evaluates access; it does not authenticate users or handle HTTP responses.

## License

[MIT](LICENSE)
