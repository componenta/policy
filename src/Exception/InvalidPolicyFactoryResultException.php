<?php

declare(strict_types=1);

namespace Componenta\Policy\Exception;

use UnexpectedValueException;

/** A configured factory returned an object that is not a policy. */
final class InvalidPolicyFactoryResultException extends UnexpectedValueException implements PolicyExceptionInterface
{
}
