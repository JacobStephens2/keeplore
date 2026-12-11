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

### Recover after a database server replacement

Take a logical backup and test the restore on the intended server version before replacing database packages. If MariaDB is already running with only system schemas and the original MySQL data is preserved at `/var/lib/mysql-8.0`, recover Keeplore as follows.

1. Start a copy of the preserved data directory with the matching MySQL version on an isolated socket. Export the Keeplore schema and data with `mysqldump --socket=<isolated-socket> --single-transaction --skip-add-drop-table --no-tablespaces --set-gtid-purged=OFF --hex-blob --routines --events --triggers <keeplore-database>`. Keep the original data directory and dump available during recovery.
2. Test the import on an isolated instance of the target version. MariaDB 10.11 rejects MySQL's `utf8mb4_0900_ai_ci` collation. For the Keeplore dump, map that collation to `uca1400_nopad_ai_ci` in the table definitions of a copy of the dump. The mapping keeps case-insensitive, accent-insensitive, no-pad comparisons and uses MariaDB's UCA 14 sort weights. Compare row counts for every table with the source and check that the release can read its required schema. [MariaDB collation reference](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/supported-character-sets-and-collations)
3. Confirm the Keeplore schema and application account are absent on the active server. Create the schema with its source character set and default collation, import the verified dump, and compare row counts again. Recreate the local Keeplore account using the configured password and the source schema grants. MariaDB 10.11 requires a compatible authentication plugin such as `mysql_native_password` for the restored account. [MariaDB authentication reference](https://mariadb.com/docs/server/reference/plugins/authentication-plugins/authentication-plugin-mysql_native_password)
4. Run `sudo /usr/local/libexec/keeplore/keeplore-health.sh` against the serving release and verify that `/api/health` returns HTTP 200 with `{"healthy":true}` before attempting another promotion.

## Production shared paths

`KEEPLORE_SHARED_PATHS` in `/etc/voice-agent/keeplore.conf` is the list `install-keeplore-release.sh` symlinks from `/opt/keeplore/shared` into each Release. It must include `cache`. Staging already does (`deploy/install-keeplore-staging.sh`). Without that link, `Cache` cannot `mkdir` in the read-only Release and type-name lookups hit the database on every request.
