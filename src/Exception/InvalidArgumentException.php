<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

/**
 * An argument cannot be sent: an invalid option, a query value that is not a scalar or list,
 * or a body that cannot be encoded as JSON.
 */
final class InvalidArgumentException extends \InvalidArgumentException implements FreeAstroException
{
}
