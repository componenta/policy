<?php

declare(strict_types=1);

namespace Componenta\Policy\Tests\Fixture\AttributeTargets;

use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Policies\CallbackPolicy;

final class WithCallbackPolicy
{
    #[CallbackPolicy(self::allowCallback(...))]
    public function method(): void {}

    private static function allowCallback(object $actor, ContextInterface $context): true
    {
        return true;
    }
}
