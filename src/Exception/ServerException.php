<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

/**
 * 5xx: the API failed; safe GET requests are retried automatically first.
 */
class ServerException extends ApiException
{
}
