<?php

declare(strict_types=1);

namespace Componenta\Policy\Exception;

/** Built-in provider resolution exceeded the work or nesting budget. */
final class PolicyProviderCapacityException extends PolicyException
{
}
