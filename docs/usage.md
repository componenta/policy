# Usage and API guide

[README](../README.md) · [Русский](usage.ru.md) · [Development integration](development.md)

This guide describes the 4.x development line. Namespace abbreviations below are relative to `Componenta\Policy` unless stated otherwise.

## Authorization contract

`PolicyInterface::enforce(object $actor, Context\ContextInterface $context): true|Exception\DenyReason` evaluates one rule. Only `true` grants access. A denial is an ordinary result; missing required data, incompatible actor capabilities, invalid configuration and evaluation failures are exceptions.

`PolicyEnforcer` is the application entry point. Its three methods accept an action ID, an object and either a context object or an array of attributes. Arrays are passed to `ContextFactoryInterface::create($actionId, $attributes)`; context objects are passed unchanged. `check()` returns `true|AccessDenied`, `can()` returns `bool`, and `enforce()` returns `void` or throws `AccessDeniedException` for a denial. Each call performs a new evaluation. The methods `withProvider()`, `withFactory()` and `withBehavior()` return new enforcers with only the selected dependency changed.

`MissingPolicyBehavior::DENY` is the default. `ALLOW` applies only when resolution returns `null`, never to an explicit denial or error. Context attributes cannot change this setting.

Action IDs are non-empty strings that PHP does not convert to integer array keys. For example, `posts.read`, `042` and `+42` are valid; `''`, `0` and `42` are not. This avoids accidental reindexing during configuration composition. Domain IDs are matched exactly. For class and method IDs, use canonical class and method names.

## Actors and collections

There is no universal actor interface. A policy requires only the capabilities it uses.

| Contract | Meaning |
|---|---|
| `Actor\ActorAwareInterface` | Carries an actor in an `object $actor` property |
| `Actor\ActorProviderInterface` | Resolves an actor via `getActor(): ?object` |
| `ActionIdAwareInterface` | Carries a string `$actionId` property |
| `Actor\PermissionAwareInterface` | Exposes a permission collection through `$permissions` |
| `Actor\RoleAwareInterface` | Exposes one role through `$role` |
| `Actor\RoleCollectionAwareInterface` | Exposes a role collection through `$roles` |
| `Actor\RoleInterface` | A stable string `$name` and a permission collection |
| `Componenta\Identity\IdentityInterface` | Exposes a UUID through `$uuid` |

`Guest` represents an explicit anonymous actor. `GuestActorProvider` returns a new guest. A `null` result from another actor provider means no actor was resolved; the library does not convert it to a guest. Obtain and validate actors in the application or its authentication integration.

`RoleCollection` and `PermissionCollection` are ordered sets keyed by canonical name. Permissions expose their names through `PermissionInterface::getName(): string`. Their collection interfaces provide `contains()`, `toArray()`, iteration and counting. The concrete collections also provide `add()` and `remove()`. Adding the same name replaces its entry without moving it; removing and re-adding appends it. An object or its name can be used for lookup or removal.

When comparing collections, `ContainsMode::ANY` requires at least one match; `ALL` requires every requested entry. An empty requested collection yields false for ANY and true for ALL. Numeric-looking names follow PHP array-key normalization (for example `1` and `01` are distinct string names, and the former may be exported as an integer key).

Names must remain stable while registered. Remove the original key before renaming and re-registering an object. Built-in collections reject inconsistent entries when encountered by indexed lookup or enumeration. A lookup for a missing key does not scan unrelated entries. Each lookup or export uses a shallow membership snapshot, not an atomic transaction or a clone of its objects.

## Built-in policies

| Policy in `Policies` | Arguments and semantics |
|---|---|
| `Allow` | Always grants access |
| `Deny` | Optional reason; always denies |
| `RolePolicy` | A string or array of strings; any matching role is sufficient; an empty list denies |
| `PermissionPolicy` | One permission, a permission collection or an array of permission objects; mode defaults to ALL; empty requirements are invalid |
| `OwnerPolicy` | Requires `OwnableInterface` in context attribute `resource` and an actor implementing Identity's `IdentityInterface`; compares UUID values using `equals()` |
| `HierarchyPolicy` | Optional hierarchy strategy; compares actor roles against the context attribute `target` |
| `CallbackPolicy` | A closure implementing the authorization rule |
| `AllOf` | All policies must grant access; returns the first denial; empty composition grants access |
| `OneOf` | Any policy may grant access; returns the last denial when all deny; empty composition denies |

`AllOf` and `OneOf` accept policy instances as variadic arguments or through `of(iterable $policies)`. The factory takes each yielded policy by value in order, even when a generator reuses the same reference or key. Evaluation stops as soon as the result is determined. Evaluation errors propagate.

`RolePolicy` and `HierarchyPolicy` accept roles and role collections directly, and also collect roles exposed by `RoleAwareInterface` and `RoleCollectionAwareInterface`. `PermissionPolicy` uses the union of direct permissions and permissions from all these role sources. Required permission names are captured at construction; distinct role and permission-collection objects are inspected once per evaluation. It still validates all permission sources after finding sufficient permissions. Empty role collections are valid sources, not invalid actors.

All four protected policies (role, permission, ownership and hierarchy) deny a guest normally. Unsupported non-guest actors cause `InvalidPolicyActorException`. Required context attributes for ownership and hierarchy must be valid even for guests.

### Role hierarchy

A native comparison uses `Actor\HierarchicalRoleInterface::outranks(RoleInterface $other): bool`. Alternatively, pass a `RoleHierarchyInterface` implementation to `HierarchyPolicy`. An explicit strategy is the only comparison authority; native comparison is not used as a fallback.

One actor role must strictly outrank every target role. Combining superiority from different actor roles is insufficient. Empty actor or target sets deny access. In native mode, all actor roles must support hierarchy before comparisons begin if both sets are nonempty; otherwise `UnsupportedRoleHierarchyException` is thrown. Target roles need only implement `RoleInterface`.

The built-in strategies in the `Actor` namespace are:

- `RankRoleHierarchy(array $ranks)`: strictly greater integer rank; equal ranks and unknown roles never grant superiority.
- `GraphRoleHierarchy(array $edges)`: maps each superior role to a list of directly inferior role names. Superiority is transitive. All cycles are rejected, including cycles in disconnected components and self-loops. Target-only vertices are included, duplicate edges are harmless, and independent branches are incomparable.
- `CallbackRoleHierarchy(Closure $callback)`: invokes a closure with the original two roles. Equal canonical names are rejected before invoking the closure. The application must supply a consistent strict relation.

```php
use Componenta\Policy\Actor\GraphRoleHierarchy;
use Componenta\Policy\Actor\RankRoleHierarchy;
use Componenta\Policy\Policies\HierarchyPolicy;

$ranked = new HierarchyPolicy(new RankRoleHierarchy([
    'admin' => 100,
    'editor' => 50,
    'reader' => 10,
]));

$graph = new HierarchyPolicy(new GraphRoleHierarchy([
    'admin' => ['editor', 'auditor'],
    'editor' => ['reader'],
    'auditor' => ['reader'],
]));
```

Rank and graph strategies capture their configuration on construction. Use canonical names within one authorization scope; separate scopes can use separate strategies. Rank lookup is O(1) on average. Graph storage, construction and worst-case comparison are O(V + E); comparisons use O(V) additional space. There is no transitive-closure matrix or decision cache.

A role instance never outranks itself. Shared role collections are enumerated once per evaluation; repeated instances are deduplicated by identity, not name. The same actor and target share one role snapshot.

### Custom and callback policies

Implement `PolicyInterface` directly for a custom rule, or extend `Policies\AbstractPolicy` to use its protected `deny(string $value): DenyReason` helper.

```php
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Policies\CallbackPolicy;

$policy = new CallbackPolicy(
    static function (object $actor, ContextInterface $context): true|DenyReason {
        return $context->getAttribute('editingClosed', false) === true
            ? new DenyReason('Editing is closed')
            : true;
    },
);
```

The closure is called with the current actor and context; a narrower actor parameter type is permitted. It must return exactly `true` or `DenyReason`, not false or null. A returned reason retains its identity. Foreign errors (including a native type error) are wrapped in `CallbackPolicyException`; an invalid callback result also raises this exception. Existing `PolicyExceptionInterface` exceptions propagate unchanged. The original throwable is available via `getPrevious()` when a failure was wrapped.

The hierarchy callback similarly requires a boolean result and reports foreign failures or invalid results as `CallbackRoleHierarchyException`. Neither callback adapter injects services. For rules needing DI services, prefer a policy class resolved through `Attribute\Policy`.

## Context

`ContextInterface` provides `getAttribute($name, $default = null)`, `hasAttribute($name)`, `toArray()`, `withAttribute($name, $value)`, `withAttributes($attributes)` and `withoutAttribute($name)`. Mutation-like methods return new contexts. Explicit null is a present value.

The default implementation isolates PHP references inside arrays, including recursive references, while retaining object and resource identity. Keys, order and the next automatic integer index are preserved for nested arrays. This is not deep immutability of domain objects. Numeric string attribute names follow PHP array-key rules.

Inspection and reference copying each have a 100,000-entry budget shared across attributes for a construction or export. Inspection includes top-level entries. Repeated arrays count separately. A nested reference shared by several attributes is copied once per operation. The aliases remain linked within one export, isolated from the input, the context and later exports. Exceeding the budget raises `ContextCapacityException`. Large domain resources should be passed as objects.

## Policy providers

`PolicyProviderInterface::provideFor(string $actionId): ?PolicyInterface` returns a policy or null when none applies. A resolution failure must not be reported as a miss.

| Provider | Resolution |
|---|---|
| `ArrayPolicyProvider` | Map of action IDs to policy objects or callable factories |
| `AttributePolicyProvider` | PHP attributes on a class or method |
| `CompositePolicyProvider` | First non-null result, without consulting later providers |
| `AllOfPolicyProvider` | Combines all found policies with AND |
| `OneOfPolicyProvider` | Combines all found policies with OR |

AND/OR providers return null when no provider matches and return the policy unchanged when exactly one matches. They resolve all constituent providers before evaluation. Resolution failures propagate even if one of the other policies could grant access.

The array provider accepts a PSR-11 container and an optional map. It captures the map entries and callable pairs before validating action IDs. Changing a referenced array slot cannot replace a registration. A registered callable receives the container on each resolution and must return a `PolicyInterface`. A registered policy object takes precedence over its callable behavior and retains its application-defined lifetime.

Configure provider chains during application startup. `add()` and `prepend()` reject direct and indirect registration cycles before mutation. Shared acyclic chains and repeated registrations are allowed. Each root resolution has a shared budget of 10,000 provider visits and 128 active chain levels, including the root. Each provider edge and nested public chain entry consumes one visit; the root entry is free. Re-entry into an active chain with the same action ID is rejected. State is isolated between the main execution and individual Fibers, and cleared on completion or error. Consumed work is not refunded by a nested failure. Custom providers must limit work outside the built-in chains, including work delegated into separate Fibers.

## Attributes

Use attribute-compatible policy constructors directly or reference a policy class via `Attribute\Policy`. Its constructor accepts a policy class name and optional named constructor arguments. `AttributePolicyProvider` resolves references through `Componenta\DI\FactoryInterface` and checks the resulting object. A class that is both a direct policy and a policy reference is ambiguous and rejected. Subclassing the readonly `Attribute\Policy` attribute is supported.

```php
use Componenta\Policy\Attribute\AllOf;
use Componenta\Policy\Attribute\Policy;
use Componenta\Policy\Policies\OwnerPolicy;
use Componenta\Policy\Policies\RolePolicy;

#[AllOf(new RolePolicy('editor'), new Policy(OwnerPolicy::class))]
final class UpdatePost {}
```

The example requires both the editor role and ownership; supply `resource` in the context. `Attribute\AllOf` and `Attribute\OneOf` accept direct policy instances and references. Empty attribute compositions have the same behavior as runtime compositions. Use `Deny` rather than an empty AND placeholder when an action must be restricted.

Multiple declarations on one target are combined with AND in declaration order. Class lookup collects class-level declarations from the child through its parent classes. Method lookup reads the reflected method's declarations (including inherited non-overridden methods), and does not add class-level policies. An integration requiring both levels must check both or compose them explicitly.

Direct attributes are instantiated on each resolution. References are passed to the DI factory each time; a factory may intentionally return a shared object. Unrelated attributes are not instantiated. For callback attributes use a static closure or a first-class callable, for example `#[CallbackPolicy(self::decide(...))]`; native constant expressions do not allow arrow functions or captured variables. PHP 8.5.13+ is required for correct private callable scope when the callable is declared in a shared trait.

Use `#[HierarchyPolicy]` for native comparison, or a reference to `HierarchyPolicy` with a configured `RoleHierarchyInterface` service for external comparison.

## Configuration and DI

Register `ConfigProvider` in the application's configuration composition. It registers `PolicyEnforcer`, `PolicyProviderInterface`, `ContextFactoryInterface` and `ActorProviderInterface`. Here is a complete bootstrap example for the current Componenta dependency versions:

```php
use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\ConfigKey;
use Componenta\Policy\ConfigProvider;
use Componenta\Policy\MissingPolicyBehavior;
use Componenta\Policy\Policies\Allow;
use Componenta\Policy\Policies\Deny;
use Componenta\Policy\PolicyEnforcer;

$composition = (new ConfigFactory())->create(
    new Environment([]),
    new ConfigProvider(),
    static fn (): array => [
        ConfigKey::POLICY => [
            ConfigKey::POLICIES => [
                'posts.read' => new Allow(),
                'posts.delete' => new Deny('Deletion is disabled'),
            ],
            ConfigKey::MISSING_POLICY_BEHAVIOR => MissingPolicyBehavior::DENY,
        ],
    ],
);

$container = (new ContainerFactory())->create(
    $composition->config,
    $composition->dependencies,
);

$enforcer = $container->service(PolicyEnforcer::class);
$actor = new Guest();

$enforcer->can('posts.read', $actor);   // true
$enforcer->can('posts.delete', $actor); // false
$enforcer->can('unknown', $actor);      // false
```

| Configuration key | Value |
|---|---|
| `ConfigKey::POLICY` | Array containing the following entries |
| `ConfigKey::POLICIES` | Map of action IDs to policy instances or callable factories |
| `ConfigKey::PROVIDERS` | List of classes implementing `PolicyProviderInterface` with consecutive integer keys starting at zero. Interface names are rejected before any service lookup. |
| `ConfigKey::MISSING_POLICY_BEHAVIOR` | `MissingPolicyBehavior` enum; DENY by default |

Absent entries use defaults; explicit null and incorrect types are errors. Policy maps and provider declarations are validated at factory construction; callable results are validated on resolution. Configuration-aware factories receive `Componenta\Config\ContainerValue`, which provides both the container and the configuration.

The default factory checks the configured map first, then custom providers in order, then native attributes. A match can replace a rule from a later provider; use `AllOfPolicyProvider` when every matching provider must constrain access.

## Errors and security

`DenyReason` describes a denial and may identify its originating policy class. `AccessDenied` includes the action ID, reason, actor and context. `AccessDeniedException` exposes the denial through `$denied` and defaults to code 403. It is not a policy evaluation error.

Library evaluation and configuration errors implement `PolicyExceptionInterface`. In particular:

| Exception | Cause |
|---|---|
| `InvalidActionIdException` | Invalid action identifier |
| `InvalidPolicyActorException` | Unsupported actor capabilities |
| `MissingPolicyContextAttributeException` | Required attribute absent |
| `InvalidPolicyContextAttributeException` | Attribute of the wrong type |
| `InvalidPolicyConfigurationException` | Malformed configuration or recursive provider declaration/resolution |
| `InvalidPolicyFactoryResultException` | Factory did not produce a policy |
| `InvalidRoleCollectionException`, `InvalidPermissionCollectionException` | Invalid collection element or inconsistent registered name |
| `UnsupportedRoleHierarchyException` | Native role comparison is unavailable |
| `CallbackPolicyException`, `CallbackRoleHierarchyException` | Callback evaluation failed |
| `ContextCapacityException`, `PolicyProviderCapacityException` | Work or nesting limit exceeded |

Foreign exceptions from collaborators may propagate unchanged, except where a callback adapter explicitly wraps them. Do not treat evaluation errors as grants, use an unverified request payload as the actor or context, or automatically serialize denial details to clients. Keep the default DENY behavior for protected actions.

## Migration to 4.x

- Update PHP and Componenta dependencies according to [development integration](development.md).
- Replace the universal actor contract with the specific capabilities needed by each policy; pass `Guest` explicitly when appropriate.
- Use `RoleInterface::$name` and a separate native or external hierarchy contract.
- Update `AbstractPolicy` subclasses that used `extractRole()` to read the actor capability they need.
- Set missing-policy behavior in trusted enforcer configuration, not context attributes.
- Handle explicit `null` values where applications previously expected a fallback. `getAttribute()` now uses its default only when the attribute is absent.
- Replace action IDs that PHP normalizes to integer array keys with stable named identifiers such as `orders.read`.
- Recreate a permission policy after changing its declared permission requirements. Policy 4 captures the required names when the policy is created.
- Review the declaration order when mixing policy attributes on one class or method. That order determines which rule runs first.
- Remove the `componenta/policy-app` dependency and obsolete `compiled_policies`, `compiled_policies_file`, `compiled_policies_strict` settings. Register this package's `ConfigProvider` directly. Disk policy compilation is no longer used.
- Review class/method action IDs, provider precedence and exception handling before upgrading integrations.
