<?php

declare(strict_types=1);

namespace Componenta\Policy\Policies;

use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\Policies\Internal\ComposesPolicies;

/**
 * AND-composition: passes only when every inner policy passes.
 * Short-circuits on the first denial and returns its reason. An empty set is vacuously true.
 */
final class AllOf extends AbstractPolicy
{
    use ComposesPolicies;

    public function enforce(object $actor, ContextInterface $context): true|DenyReason
    {
        foreach ($this->policies as $policy) {
            $result = $policy->enforce($actor, $context);

            if ($result !== true) {
                return $result;
            }
        }

        return true;
    }
}
