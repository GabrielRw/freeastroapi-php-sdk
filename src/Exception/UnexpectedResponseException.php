<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

/**
 * A successful response whose body could not be decoded as the documented JSON.
 */
class UnexpectedResponseException extends ApiException
{
}
