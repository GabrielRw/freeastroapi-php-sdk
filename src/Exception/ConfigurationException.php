<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

use LogicException;

/**
 * The client cannot be built: no API key, or no PSR-18 HTTP client / PSR-17 factory installed.
 */
final class ConfigurationException extends LogicException implements FreeAstroException
{
}
