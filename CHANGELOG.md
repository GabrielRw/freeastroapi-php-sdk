# Changelog

## 0.1.0

- First release of the official PHP SDK (`freeastroapi/sdk`, namespace `FreeAstroApi\Sdk`) for PHP 8.1 and newer.
- Cover every operation in the public FreeAstroAPI OpenAPI document (142 operations): Western, Vedic (v1 and v2), Chinese BaZi, numerology, natal charts and reports, transits, ephemeris, horoscopes (v1-v3), AI reports, space charts, geo, Moon and sky events. Resource and method names match the TypeScript and Python SDKs (`$client->western->natal->insights()`); the latest API version keeps the plain name and older ones get a `V1`/`V2` suffix.
- Generate resources, PHPStan/Psalm array-shape type aliases (`FreeAstroApi\Sdk\Schemas`) and the `Operations::ALL` table from the vendored spec (`spec/freeastro.json`) with the in-repo generator (`generator/generate.php`).
- Send requests through any PSR-18 client with PSR-17 factories, discovered with `php-http/discovery`; the `timeout` option is applied to Guzzle or Symfony HttpClient when the SDK creates the client.
- Read the API key from `FREEASTRO_API_KEY` and the base URL from `FREEASTRO_BASE_URL` when not passed.
- Retry replay-safe requests (GET/HEAD/OPTIONS, or with an idempotency key or `retry: true`) on network errors and 408/429/5xx with exponential backoff, honouring `Retry-After`.
- Map errors to `ValidationException`, `AuthenticationException`, `PermissionDeniedException`, `NotFoundException`, `ConflictException`, `RateLimitException`, `ServerException` and `ApiException` (status, body, error code, request id), plus `NetworkException`.
- Return SVG, Markdown, PNG and PDF responses as strings; `request()` and `requestRaw()` reach any other endpoint.
- CI on PHP 8.1-8.4 (PSR-12, PHPStan level max, PHPUnit), Prism contract tests for every operation, a daily spec sync pull request, a daily live smoke test and a tag-triggered GitHub release.
