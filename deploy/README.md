# Staging

https://staging.keeplore.app/ serves a branch before it merges to `main`.

Same database as production. Separate session cookie (`domain=staging.keeplore.app`). A brown **Staging** bar appears once a commit that includes the banner is promoted.

## How a PR gets there

A same-repo PR against `main` runs `.github/workflows/deploy-keeplore-staging.yml`. GitHub Actions SSHes as `keeplore-deploy` and runs:

```
sudo -n /usr/local/libexec/keeplore/promote-keeplore-staging.sh <head-sha>
```

That fetches the SHA into the root-owned source mirror, lints PHP, and points `/opt/keeplore/staging/current` at it. Fork PRs are ignored.

To promote a SHA by hand:

```
sudo /usr/local/libexec/keeplore/promote-keeplore-staging.sh <40-char-sha>
```

Host copies of the scripts live in `/usr/local/libexec/keeplore/`. This directory is the versioned source; install with `sudo install -m 0755 deploy/*.sh /usr/local/libexec/keeplore/`.

## Production database before promotion

Apply required schema migrations to the shared Keeplore database before promoting a release. The deployment probes `/api/health` on the API host and rolls back if a required column or table is missing.

An existing BoardGameGeek poll index needs [`add-bgg-poll-best-open-only.sql`](../database/migrations/add-bgg-poll-best-open-only.sql). Apply it after [`add-bgg-poll-index.sql`](../database/migrations/add-bgg-poll-index.sql). The migration adds `bgg_poll_best_players.open_only` and backfills it from the stored Best poll text. It is safe to rerun.

If `/api/health` returns HTTP 500 for both the new release and the restored release, check the API virtual host's Apache error log. A `mysqli_sql_exception` with `Access denied` in `api/private/database_functions.php` means the connection failed before the schema check. Verify that the active database server has the Keeplore database and the account configured in `/opt/keeplore/shared/private/environment_variables.php`.

Replacing MySQL with MariaDB can leave the original data directory at `/var/lib/mysql-8.0` while the active server starts with only system schemas. To recover, start a copy of the preserved data directory with its matching MySQL version on an isolated socket, then export the Keeplore database for import into the intended server. Restore the Keeplore application's database account and grants there. Verify that the current release returns HTTP 200 with `{"healthy":true}` from `/api/health` before attempting another promotion.

## Production shared paths

`KEEPLORE_SHARED_PATHS` in `/etc/voice-agent/keeplore.conf` is the list `install-keeplore-release.sh` symlinks from `/opt/keeplore/shared` into each Release. It must include `cache`. Staging already does (`deploy/install-keeplore-staging.sh`). Without that link, `Cache` cannot `mkdir` in the read-only Release and type-name lookups hit the database on every request.
