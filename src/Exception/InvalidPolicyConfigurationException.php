<?php

declare(strict_types=1);

namespace Componenta\Policy\Exception;

use InvalidArgumentException;

/** An invalid policy declaration, registration or DI configuration. */
final class InvalidPolicyConfigurationException extends InvalidArgumentException implements PolicyExceptionInterface
{
}
