# Threat model

This states what Keeplore protects, who can reach it, and which risks are accepted, so a security review rates findings against a stated scope instead of assuming the worst. Read it before rating a finding.

## What this protects

- **The production site.** `https://keeplore.app` serves `ui/` and `https://api.keeplore.app` serves `api/`, both from the current Release under `/opt/keeplore/current` on Jacob's Apache host. `private/` sits outside both document roots. `https://staging.keeplore.app` serves a branch before merge and shares the production database (`deploy/README.md`).
- **Account data in one MySQL database** (`docs/DATABASE_SCHEMA.md`): usernames, emails, bcrypt password hashes, items and their uses, people (names and birth years of the players an account records), playgroups, events, proposal outcomes, aversions, SHA-256 hashes of agent keys (`private/classes/AgentKeys.php`), and rate-limit rows keyed by IP address.
- **Server secrets**, defined in `private/environment_variables.php` on the host and never committed (`private/environment_variables_template.php` lists the names): `DB_PASS`, `SMTP_USER`, `SMTP_PASS`, `JWT_SECRET`, `ARTIFACTS_API_KEY`.
- **The deploy path.** `.github/workflows/deploy-keeplore.yml` runs on push to `main` and SSHes with `KEEPLORE_DEPLOY_KEY_B64` to the `KEEPLORE_DEPLOY_USER` account, which may only run `sudo -n /usr/local/libexec/keeplore/promote-keeplore-main.sh <sha>`. The workflow validates the host, user and 40-character SHA before sending them.
- **The Android release.** `.github/workflows/android-release.yml` (manual dispatch only) signs `app.keeplore` with `KEEPLORE_ANDROID_KEYSTORE_B64`, `KEEPLORE_ANDROID_KEYSTORE_PASSWORD` and `KEEPLORE_ANDROID_KEY_PASSWORD`, checks the certificate against `ui/.well-known/assetlinks.json`, and publishes the APK and AAB as a GitHub release. The release job uses the main-only `android-release` environment. Use `gh secret set <name> --env android-release` to keep signing values in that environment and out of repository Actions secrets. The app loads `https://keeplore.app` (`capacitor/capacitor.config.json`).

## Who can supply input, and how far each is trusted

| Principal | Trust | Reaches the code through |
|---|---|---|
| Jacob Stephens (sole maintainer) | Full. The only account with write access, the only release approver and the only deployer. | Commits, tags, workflow dispatch, repository settings |
| thirdshift agents running as Jacob's account | Full, the same as the maintainer (unattended Harness sessions are trusted by design). | Pull requests reviewed by CI and the Security review |
| Anonymous visitors | Untrusted | `ui/login.php`, `ui/register.php`, `ui/reset-password/`, guest mode (`run_guest_or_logout` in `private/auth_functions.php`), `ui/api-docs.php`, `/api/health` (`api/index.php`) |
| Signed-in users | Untrusted toward every other account | Every other page under `ui/`, and `api/*.php` with the session's `access_token` cookie |
| Agent-key holders | Untrusted beyond their own account, read and kept toggle only | `api/*.php` with `Authorization: Bearer ak_...` (`private/classes/ApiCaller.php`, ADR `docs/adr/0002-agent-access-http-read-kept-toggle.md`) |
| BoardGameGeek | Untrusted data | Responses from `https://api.geekdo.com/api` parsed in `private/bgg_lookup.php`, `private/bgg_ratings.php` and `private/classes/BggImports.php` |
| Upstream GitHub-owned actions (`actions/*`, `github/*`) and the npm registry | Trusted platform. A compromise of these is out of scope except as defence in depth. | CI and release workflows |
| Third-party actions and dependencies | Partly trusted. Pinning and lockfile integrity are expected. | CI, release workflows, `composer.lock`, `capacitor/package-lock.json` |

## Boundaries this project enforces

- **Page access.** `require_login()` gates signed-in pages and `require_login_or_guest()` gates the read pages guests may also see (`private/auth_functions.php`).
- **API identity and ownership.** `ApiCaller::fromCredentials` (`private/classes/ApiCaller.php`) resolves exactly one credential: an access token (rejected if issued before the last password change, `private/classes/AccountAccessTokens.php`), an agent key, or the master key. A session or agent key acts only for its own user, whatever the request names. Agent keys are refused everything except reads and the kept toggle, and a completed password reset revokes the account's active agent keys in the same transaction as the password change (`Accounts::resetPassword`, `private/classes/Accounts.php`).
- **API request limits.** `answer_api_request` (`private/api_request.php`) applies the rate limit, credential, method, a cross-site refusal for cookie-authenticated writes, and a 256 KiB body cap before decoding JSON.
- **Abuse limits.** `RateLimiter` (`private/rate_limiter.php`) caps login at 5 per 15 minutes, password reset at 3 per 15 minutes and registration at 5 per hour per IP.
- **Cookies and cross-origin.** The `access_token` cookie is `httponly` and `SameSite=Strict`; the PHP session cookie is `httponly` and `SameSite=Lax`. `api/.htaccess` sends `Access-Control-Allow-Origin` only as a fixed literal for the two API hosts. Guest entry, logout, and cookie-authenticated API writes refuse cross-site requests by `Sec-Fetch-Site`; requests authenticated by an `Authorization` header do not.
- **Output.** Pages escape user data with `h()` (`private/functions.php`).
- **CI.** All workflows default to `contents: read` except the manual Android release, which needs `contents: write` to publish. Checkouts set `persist-credentials: false`.

## Accepted risks (rate low or informational)

- **Single-maintainer release path.** A finding that requires a second account with write access who is not the release approver has no crossed boundary while Jacob is the only writer. Rate it low and note that it becomes relevant if a collaborator is added.
- **Upstream platform compromise.** A finding whose only path is a compromised or re-pointed GitHub-owned action tag, or a compromised npm CLI release, is defence in depth. Rate it low. Third-party actions pinned by mutable tag remain worth fixing at low.
- **Open registration.** Anyone can create an account, subject to the rate limit. Account creation alone is a feature, not a finding.
- **Guest mode shows the demo account.** Guests browse the read pages of the `DEMO_USER_ID` account by design. Its data is sample data.
- **The master key acts for any user.** `ARTIFACTS_API_KEY` is a server-held secret only Jacob holds, and `ApiCaller` lets it act for the user a request names. A finding that needs the key's value is out of scope; a path that leaks it is not.
- **Staging shares production data.** `staging.keeplore.app` runs unmerged branches against the production database. Only Jacob promotes to it, with `deploy/promote-keeplore-staging.sh`.
- **Old-signed Android builds stay published.** The 2.1.0 and 2.1.1 GitHub releases are signed with the previous Android certificate, which `ui/.well-known/assetlinks.json` no longer trusts (#358), so they get no verified App Links once the updated file is served. An installed copy still accepts an upgrade signed with that old key until it is uninstalled, and a password for that key remains in git history from before #349, so anyone holding an old keystore copy could still sign upgrades for those installs.

## Out of scope

- Vendored and third-party code (`vendor/`, `private/vendor/`).
- Denial of service by volume against shared hosting.
- Attacks that need access to Jacob's own devices or GitHub account.
- The host's Apache, TLS, sudoers and promotion scripts outside this repo, except as they are versioned in `deploy/`.
