<?php

declare(strict_types=1);

namespace Componenta\Policy\Policies\Internal;

use Componenta\Policy\PolicyInterface;

/** @internal Ordered inputs shared by AllOf and OneOf. */
trait ComposesPolicies
{
    /** @var array<array-key, PolicyInterface> */
    private readonly array $policies;

    public function __construct(PolicyInterface ...$policies)
    {
        $this->policies = $policies;
    }

    /** @param iterable<PolicyInterface> $policies */
    public static function of(iterable $policies): self
    {
        if (is_array($policies)) {
            return new self(...array_values($policies));
        }

        // Copy each value before the iterator reuses its reference for the next rule.
        $rules = [];
        foreach ($policies as $policy) {
            $rules[] = $policy;
        }

        return new self(...$rules);
    }
}
