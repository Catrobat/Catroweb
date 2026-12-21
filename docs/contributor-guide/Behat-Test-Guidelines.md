# Behat Test Guidelines

### A new Feature must be a new feature file.

- **A feature file** should only test exactly **one feature**.
- You might even want to split your feature into multiple different feature files.
- Try to keep Scenarios as **small** and possible. No need to check everything in one way too large scenario.
- Just test what has to be checked. No need to check the same thing twice.
- Keep the processing time as small as possible. When a scenario just checks for a button it does not need to have a background that creates multiple database entries that are not used.
- the most important thing: Try to **test for every possible scenario**.

### Prevent those timing issues

Always wait for what you reference, and only **wait on a condition**. Don't use `I wait for 1000 milliseconds`: it is either too slow or too short.

- When using stuff like `I am on '/app'` append `I wait for the page to be loaded`

- For checks like `I should be on '/app'` prepend `I wait for the page to be loaded`

- When there is some async javascript, because, for example, you clicked on some buttons, you might want to use something like `I wait for AJAX to finish`. Or it might be even better if you just wait for the object you need with something like `I wait for the element '#id' to contain 'message'`, `I wait for the element '#id' to be visible/exist/...`

### Additionally

Try not to use simple methods like `I should see 'message'`. Better check that the correct element contains the correct content with methods like `The element '#id' should contain 'message'`.

When adding steps, reuse and refactor existing context code instead of copying it, and prefer steps that wait implicitly.

## Gotchas

Traps that cost a debugging session; read them before writing or fixing a scenario.

- Assertions: API (`ApiContext`) `the client response should contain`; web (`CatrowebBrowserContext`) `the response should contain`.
- `the JSON response field :path should be :expected` compares JSON-encoded values: `should be '"member"'`.
- POST endpoints need `And I have a request header "CONTENT_TYPE" with value "application/json"`; JSON bodies go in heredocs (`"""`), not tables.
- Fixtures: admins via `there are admins:`; `created_at` via `the users are created at:`; give studios an `id` for deterministic UUIDs. `setId()` after `persist()` is ignored with AUTO_INCREMENT — insert via DBAL.
- Doctrine ManyToMany inverse collections (`$user->getFollowers()`) come back empty due to identity-map caching; query with DQL JOINs.
- The `ApiContext` client follows redirects, so a 403 may come from the redirect target after the action already ran. Add `I do not follow redirects` when asserting that an action is denied.
- `index_test.php` hardcodes `new Kernel('test', false)`; `APP_DEBUG=1` has no effect. Inspect state at `http://localhost:8080/index_test.php/` after a scenario.
- Mink `locatePath` prepends the front-controller segment even for leading-slash paths; to test that a static file is denied, request the raw origin over HTTP.
- Twig `path()` for `/{theme}/...` routes needs `theme: request_theme|default('pocketcode')` when rendered from API context.
- Flakiness: after async ops wait spinner → `I wait for AJAX to finish` → wait for the element content, then assert. Use `should not exist` when JS calls `element.remove()`. Fixed delays only as last resort.
