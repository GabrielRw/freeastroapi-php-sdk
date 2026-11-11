<?php

declare(strict_types=1);

namespace FreeAstroApi\Sdk\Exception;

/**
 * 400 Bad Request or 422 Unprocessable Entity: the request was rejected, usually a missing or invalid field.
 */
class ValidationException extends ApiException
{
    /**
     * Field errors from a FastAPI validation body (`{"detail": [{"loc": [...], "msg": "...", "type": "..."}]}`).
     *
     * @return list<array{loc: list<int|string>, msg: string, type: string}>
     */
    public function getErrors(): array
    {
        $details = $this->getDetails();
        if (!is_array($details) || !isset($details['detail']) || !is_array($details['detail'])) {
            return [];
        }
        $errors = [];
        foreach ($details['detail'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $loc = [];
            foreach (is_array($item['loc'] ?? null) ? $item['loc'] : [] as $part) {
                if (is_int($part) || is_string($part)) {
                    $loc[] = $part;
                }
            }
            $errors[] = [
                'loc' => $loc,
                'msg' => is_string($item['msg'] ?? null) ? $item['msg'] : '',
                'type' => is_string($item['type'] ?? null) ? $item['type'] : '',
            ];
        }

        return $errors;
    }
}
