# Android Restore Credentials

After a device transfer or a cloud restore, Pocket Code signs the user back in without a login. The app keeps a WebAuthn "restore key" in Google Play services; on the new device it signs a server challenge with it and gets a session of its own. Sharing the old refresh token would not work: refresh tokens rotate on use, so two installations with one token log each other out.

## API

All under `/api/restore-credentials`, JSON, `Cache-Control: no-store`. Request and response examples are in `src/Api/OpenAPI/specification.yaml`.

| Route                        | Auth                    | Answer                                                                            |
| ---------------------------- | ----------------------- | --------------------------------------------------------------------------------- |
| `POST /registration/options` | bearer                  | 200 creation options for `CreateRestoreCredentialRequest`                         |
| `POST /registration/verify`  | bearer                  | 201 `{"credential_id"}` once the key is stored                                    |
| `POST /sign-in/options`      | anonymous, per-IP limit | 200 `{"challenge","rpId","allowCredentials":[],"userVerification":"discouraged"}` |
| `POST /sign-in/verify`       | anonymous, per-IP limit | 200 `{"token","refresh_token"}`, a new session                                    |
| `POST /revoke`               | bearer                  | 204, also for unknown or foreign ids                                              |
| `POST /handoff`              | BEARER cookie only      | 201 `{"handoff_code","expires_in"}`                                               |
| `POST /handoff/exchange`     | anonymous, per-IP limit | 200 `{"token","refresh_token"}`                                                   |

Bodies of the verify routes are Android's `responseJson` / `authenticationResponseJson` as JSON objects, not strings. Every verification failure is the same 401 `ErrorResponse`, also for unknown, revoked, suspended or deleted accounts; malformed bodies are 400; without configured certificates the ceremony routes answer 503. `restore_credentials_burst` (60 per 15 minutes per IP) limits the anonymous routes.

## How it works

- `RestoreCredentialService` builds and verifies the ceremonies with `web-auth/webauthn-lib`. It checks the ceremony type, the challenge, the RP id hash, the origin (only the configured app signing certificates), user presence, the signature, and that the assertion's user handle is the key's own. The user-verified flag is not required: restore keys are silent. Registration doesn't require user presence either; it is authenticated by the bearer token and a challenge bound to that account. Signature counters are not checked, as every transfer copies the key.
- `user.id` is an HMAC of the account id with `APP_SECRET`: opaque and stable. Each key's stored record keeps the handle it was made with, so changing the secret doesn't break existing keys.
- Challenges live in `restore_credential_challenge`, not the session (the API is stateless and runs on several servers): 5 minutes, single use, bound to the operation and, for registration, the account. Using one deletes the row; only the request whose `DELETE` removed it goes on, so of two competing submissions exactly one gets a session. Failed attempts use the challenge up too.
- Keys live in `restore_credential`: several per account, the credential id unique, never moved to another account. A key that is revoked stays (so it can't be registered again); deleting the account deletes its keys.
- A password change or reset, a suspension, or any other bump of `credentials_changed_at` revokes all keys of the account (`PasswordSessionService::revokeRestoreCredentials()`). Sign-in also refuses keys older than the last credentials change and suspended accounts, so a stale backup can't bring the session back. A rename keeps the keys.
- WebView handoff: when the user signs in on the web page inside the app's WebView, the app has no session of its own. The app opens `/app/login?app_handoff_challenge=<S256 of a code_verifier>`; after the password login the page asks `POST /handoff` (cookie session only) for a 60-second code bound to that challenge and navigates to its target with `#app_handoff_code=<code>`. The app catches that URL and exchanges code and verifier for its own session. The code is useless without the verifier and is never a bearer token. Google sign-in needs no handoff: Google refuses OAuth in embedded WebViews, so the login page hides its button there, and the app signs Google users in natively via `POST /api/authentication/oauth`, which returns the app's own session.

## Configuration

| Variable                                  | Meaning                                                                                                                                   |
| ----------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| `RESTORE_CREDENTIALS_RP_ID`               | WebAuthn RP id, `share.catrobat.org` (also on test servers)                                                                               |
| `RESTORE_CREDENTIALS_ANDROID_CERT_SHA256` | SHA-256 fingerprints of the app signing certificates, comma-separated; the allowed origins are `android:apk-key-hash:<base64url of each>` |
| `RESTORE_CREDENTIALS_ANDROID_PACKAGES`    | Packages in `/.well-known/assetlinks.json`, default `org.catrobat.catroid`                                                                |

- **Production** (`.env.prod`) uses Pocket Code's Play App Signing certificate (`O=Catrobat`, read from the Play-installed APK). If a deployment has no fingerprint, the restore routes answer 503 and `assetlinks.json` is `[]`.
- **Dev** (`.env.dev`) uses Catroid's committed debug keystore. Never put that one into production: anyone can sign with it.
- **Tests** use a made-up identity and a software authenticator (`tests/PhpUnit/Security/RestoreCredentials/`), so test signatures can't pass anywhere else.
- `assetlinks.json` grants `handle_all_urls` and `get_login_creds` (passkeys, password autofill). Restore keys themselves don't need it.
