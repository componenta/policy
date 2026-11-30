<?php

declare(strict_types=1);

namespace Componenta\Policy\Provider\Internal;

use Componenta\Policy\Exception\InvalidPolicyConfigurationException;
use Componenta\Policy\Exception\PolicyProviderCapacityException;

/** @internal Work budget and active chain path for one resolution in one execution. */
final class ResolutionScope
{
    private const int MAX_PROVIDER_VISITS = 10_000;
    private const int MAX_CHAIN_DEPTH = 128;

    private int $remaining = self::MAX_PROVIDER_VISITS;
    private int $depth = 0;

    /** @var array<string, array<int, true>> */
    private array $active = [];

    public function visit(): void
    {
        if ($this->remaining === 0) {
            throw new PolicyProviderCapacityException(sprintf(
                'Policy provider resolution exceeds %d visits.',
                self::MAX_PROVIDER_VISITS,
            ));
        }
        --$this->remaining;
    }

    public function enter(ProviderChain $chain, string $actionId): int
    {
        $id = spl_object_id($chain);
        if (isset($this->active[$actionId][$id])) {
            throw new InvalidPolicyConfigurationException(sprintf(
                'Recursive policy provider resolution for action "%s".',
                $actionId,
            ));
        }
        if ($this->depth >= self::MAX_CHAIN_DEPTH) {
            throw new PolicyProviderCapacityException(sprintf(
                'Policy provider chain nesting exceeds %d levels.',
                self::MAX_CHAIN_DEPTH,
            ));
        }

        $this->active[$actionId][$id] = true;
        ++$this->depth;

        return $id;
    }

    public function leave(int $id, string $actionId): void
    {
        unset($this->active[$actionId][$id]);
        if ($this->active[$actionId] === []) {
            unset($this->active[$actionId]);
        }
        --$this->depth;
    }
}
