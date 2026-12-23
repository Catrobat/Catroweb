# API implementation notes

What to get right when adding or changing an endpoint under `src/Api/`; the conventions themselves are in the [API v2 ADR](../architecture/adr-api-v2-standardization.md).

- Cursor pagination: fetch `$limit + 1`, `has_more` if the extra row exists; response `{ data, next_cursor, has_more }`. The cursor encodes the sort key **and** the id (`KeysetCursorTrait`, e.g. `encodeDateKeysetCursor()`) and the query continues after `(sort_key, id)`; a bare `base64(id)` cursor skips and repeats rows on any date-ordered list.
- Generated API routes are named `open_api_server_*`; `ListLimitCapListener` caps their `?limit=` at 1000.
- `AccountStateEventListener` blocks write calls from unverified/suspended users with 403 (auth, registration, password reset, appeal exempt).
- Rate limiters: `config/packages/rate_limiter.php`, trait `src/Api/RateLimitTrait.php`. Config key `report_burst` → constructor param `$reportBurstLimiter`; admins usually exempt; 429 with null body. Key per-IP limiters with `RateLimitKey::forIp()` (one budget per IPv6 /64), also when calling `->create()` directly.
- Registration (`POST /api/users`) has two limits per IP: `registration_attempt_burst` counts every attempt before validation (validation tells whether a username or email is taken), `registration_burst` only attempts that pass validation. Failed captchas count against both, dry runs only against the first.
