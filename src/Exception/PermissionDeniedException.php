<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

/**
 * 403 Forbidden: the key is valid but the plan does not include this endpoint or quota.
 */
class PermissionDeniedException extends ApiException
{
}
