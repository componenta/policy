<?php

declare(strict_types=1);

namespace Componenta\Policy;

/**
 * Resolves an action identifier to the policy that governs it.
 *
 * Returns `null` when no rule applies; the enforcer then falls back to
 * the configured {@see MissingPolicyBehavior}. A provider must never turn a
 * configuration or resolution failure into null. Library configuration and
 * resolution errors implement PolicyExceptionInterface; exceptions from
 * collaborators may propagate unchanged.
 */
interface PolicyProviderInterface
{
    /**
     * @param string $actionId Non-empty domain string (e.g. "posts.create") or "Class::method" / "Class"; not a string PHP converts to an integer array key.
     * @throws \Componenta\Policy\Exception\InvalidActionIdException For invalid action identifiers.
     */
    public function provideFor(string $actionId): ?PolicyInterface;
}
