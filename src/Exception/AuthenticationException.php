<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

/**
 * 401 Unauthorized: the API key is missing, invalid or revoked.
 */
class AuthenticationException extends ApiException
{
}
