<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

use Throwable;

/**
 * Implemented by every exception the SDK throws, so `catch (FreeAstroException $e)` covers them all.
 */
interface FreeAstroException extends Throwable
{
}
