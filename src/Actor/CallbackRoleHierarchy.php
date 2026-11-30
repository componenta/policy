<?php

declare(strict_types=1);

namespace Componenta\Policy\Actor;

use Closure;
use Componenta\Policy\Exception\CallbackRoleHierarchyException;
use Componenta\Policy\Exception\PolicyExceptionInterface;
use Throwable;

/** Adapts a caller-supplied strict hierarchy comparison without caching decisions. */
final readonly class CallbackRoleHierarchy implements RoleHierarchyInterface
{
    /**
     * Equal canonical names never outrank. For other pairs, the callback must
     * implement a strict hierarchy relation for any role implementation.
     *
     * @param Closure(RoleInterface, RoleInterface): bool $callback
     */
    public function __construct(private Closure $callback) {}

    public function outranks(RoleInterface $actor, RoleInterface $target): bool
    {
        if ($actor === $target || $actor->name === $target->name) {
            return false;
        }

        try {
            $result = ($this->callback)($actor, $target);
        } catch (PolicyExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new CallbackRoleHierarchyException('Role hierarchy callback evaluation failed.', previous: $exception);
        }

        if (!is_bool($result)) {
            throw new CallbackRoleHierarchyException(sprintf(
                'Role hierarchy callback must return bool; %s returned.',
                get_debug_type($result),
            ));
        }

        return $result;
    }
}
