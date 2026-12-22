# Changelog

## 0.2.0

- Sync with the production API (144 operations, 983 schemas).
- Add KP horary: `vedic->kpHorary` (chart from a 1-249 number) and `vedic->kpHoraryTable` (the 249 divisions).
- **Type change:** `house` in `v1_transits_calculate` transit planets is now optional and can be `null` (was `int`).
- Add `second` to most Vedic v1 requests and `boundary_precision` to the Vedic v2 dasha requests.
- Add `ephemeris` to western transit and Vedic v2 metadata, `orb_policy` to transit timeline metadata and `day_start` to the KP ruling planets.
- Add `lang` to the bulk daily horoscope; `locale` is now a deprecated alias.

## 0.1.0

- First release of the official PHP SDK (`freeastroapi/sdk`, namespace `FreeAstroApi\Sdk`) for PHP 8.1 and newer.
- Type every response: the spec now documents a response for all 142 operations, so every JSON method returns its generated array shape (`MoonPhaseResponse`, `VedicChatResponse`, ...) instead of `mixed`; chart routes return SVG or PNG strings and `natal->report()` returns the job JSON or the PDF bytes. `Schemas` covers 975 component schemas.
- Typed errors: error bodies follow the spec's `ErrorResponse` (`detail`, `error`, `retry_after_ms`, `limit_info`); `getErrorCode()` reads `error`, `detail.error` or `code`, and the message comes from `detail` (a string or `detail.message`).
- Retry policy shared with every FreeAstroAPI SDK (`RetryPolicy`): up to 2 retries with exponential backoff (0.5 s, factor 2, full jitter, 8 s cap); 429 retried for every operation, honouring `Retry-After` and `retry_after_ms` and throwing at once when the wait exceeds 30 s; 408/5xx/network errors retried for every operation except the side-effecting ones in `RetryPolicy::SIDE_EFFECTING_OPERATIONS` unless an idempotency key or `retry: true` is given; other 4xx never retried.
- Lenient decoding: responses are decoded JSON and are never validated, so missing required fields, nulls, unknown fields and unknown enum values are returned as-is (covered by a unit test).
- Cover every operation in the public FreeAstroAPI OpenAPI document (142 operations): Western, Vedic (v1 and v2), Chinese BaZi, numerology, natal charts and reports, transits, ephemeris, horoscopes (v1-v3), AI reports, space charts, geo, Moon and sky events. Resource and method names match the TypeScript and Python SDKs (`$client->western->natal->insights()`); the latest API version keeps the plain name and older ones get a `V1`/`V2` suffix.
- Generate resources, PHPStan/Psalm array-shape type aliases (`FreeAstroApi\Sdk\Schemas`) and the `Operations::ALL` table from the vendored spec (`spec/freeastro.json`) with the in-repo generator (`generator/generate.php`).
- Send requests through any PSR-18 client with PSR-17 factories, discovered with `php-http/discovery`; the `timeout` option is applied to Guzzle or Symfony HttpClient when the SDK creates the client.
- Read the API key from `FREEASTRO_API_KEY` and the base URL from `FREEASTRO_BASE_URL` when not passed.
- Map errors to `ValidationException`, `AuthenticationException`, `PermissionDeniedException`, `NotFoundException`, `ConflictException`, `RateLimitException`, `ServerException` and `ApiException` (status, body, error code, request id), plus `NetworkException`.
- Return SVG, Markdown, PNG and PDF responses as strings; `request()` and `requestRaw()` reach any other endpoint.
- CI on PHP 8.1-8.4 (PSR-12, PHPStan level max, PHPUnit), Prism contract tests for every operation, a daily spec sync pull request, a daily live smoke test and a tag-triggered GitHub release.
