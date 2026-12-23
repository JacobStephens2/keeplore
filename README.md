# Keeplore

**Know what you own. Use what you keep.**

![Keeplore — know what you own. Use what you keep.](ui/assets/keeplore.png)

Keeplore is a self-hosted possessions tracker inspired by the Minimalists'
90/90 rule. Record when you use the things you own, see what is due for
attention, and decide what still earns its place.

Live at [keeplore.app](https://keeplore.app/).

Formerly **Artifact Manager** — see [docs/keeplore-app-name.md](docs/keeplore-app-name.md) for the naming decision record.

## Tech Stack

- **Backend**: PHP / MySQL (MySQLi) / Apache
- **Frontend**: Vanilla HTML/CSS/JavaScript
- **Auth**: JWT tokens + session-based auth with bcrypt
- **Email**: PHPMailer via SendGrid
- **Testing**: PHPUnit 10
- **Dependencies**: Composer (`firebase/php-jwt`, `phpmailer/phpmailer`)

## Features

### Item Tracking

- Create and manage items across types: board games, books, films, equipment, toys, instruments, food, drinks, and more
- Track acquisition dates, player counts, complexity, ratings
- Organize into primary/secondary collections or archive
- Candidate/exploration status for items under consideration

### Interaction Logging

- Record usage events with dates, notes, and participants
- Multi-player support per interaction
- Sweet spot tracking (ideal player counts per item)
- Per-item frequency overrides

### Usage Analysis

- Calculate interact-by dates based on configurable interaction frequency
- List items ordered by next due date to prioritize what to use next
- Default and per-item interval settings

### Proposal Outcomes

- Record explicit declines or occasions when something else was chosen for any item
- Optionally include participants, a note, and the alternative selected
- Edit or delete proposal history from the item's page
- Compare separate outcome counts from Analysis, with date filters and collection scope
- Keep proposal history separate from actual uses and interact-by dates

### Event Planning

- Create events (a beach week, a game day) and pick the games to bring from your items, including ones you don't keep yet, which the plan marks "not kept"
- Group the plan by sweet spot, age, setting or tag, then by a second of those; a game best at 6 and 8 shows under both counts
- Record a setting and note per game, tick games off as packed, and see the total planned
- Copy the plan as a plain-text checklist
- Add the players coming to an event from your people list, and remove them

Before deploying events, apply
[`database/migrations/add-events.sql`](database/migrations/add-events.sql). It only creates the
`events` and `event_items` tables and can be rerun.

Players on events need [`database/migrations/add-event-players.sql`](database/migrations/add-event-players.sql)
as well, applied after `add-events.sql`. It only creates the `event_players` table and can be rerun.

### Player & Playgroup Management

- Player profiles with priority and menu ordering
- Playgroup selection for defining active participants
- Aversion tracking

### REST API

- Per-user agent keys (`Authorization: Bearer`) for remote agents: collection, uses, and proposal reads plus the kept toggle
- Public docs at [`/api-docs`](https://keeplore.app/api-docs) (JSON at `/api-docs?format=json`)
- Agent skill and CLI helper at [`skills/keeplore/SKILL.md`](skills/keeplore/SKILL.md) (`skills/keeplore/scripts/keeplore.py`)
- JWT session cookies and a legacy shared API key for the web app
- CRUD endpoints for items, uses, types, and users
- Cursor-based and offset-based pagination
- Search and filtering
- Rate limiting (60 requests/minute per IP)
- Structured request logging

### Multi-Tenant

- Each user manages their own items, players, and data
- User roles (regular, admin)
- Registration, login, and password reset flows

## Project Structure

```
ui/                         Web-accessible frontend
├── index.php               Dashboard when signed in; marketing home when not
├── api-docs.php            Public agent API docs
├── artifacts/              Item CRUD pages
├── uses/                   Interaction recording
├── players/                Player management
├── playgroup/              Playgroup selection
├── types/                  Item type management
├── users/                  User management
├── settings/               User settings
├── explore/                Candidate exploration
├── events/                 Event planning
├── aversions/              Aversion tracking
├── shared/                 Header/footer templates
└── style.css               Global stylesheet

api/                        REST API endpoints
├── artifact.php            Single item CRUD
├── artifacts.php           Item listing/search/filters
├── uses.php                Interaction recording
├── types.php               Item types
├── players.php             Household players (read-only)
├── users.php               Person search (signed-in owner's people)
└── private/                API-specific initialization

private/                    Backend logic (not web-accessible)
├── initialize.php          App bootstrap & constants
├── database.php            Database connection
├── environment_variables.php  Config (git-ignored)
├── functions.php           CSRF & utility helpers
├── validation_functions.php   Input validation
├── auth_functions.php      Authentication logic
├── rate_limiter.php        Rate limiting
├── cache.php               File-based caching
├── app_logger.php          Structured logging
├── classes/                Owner-scoped modules (Items, People, Uses, …)
├── query_functions/        Domain-specific query modules
├── crons/                  Scheduled tasks
└── oneTimeScripts/         Migration scripts

tests/                      PHPUnit test suite
docs/                       Schema docs and naming decision record
```

## Setup

### Prerequisites

- PHP 7.x+ with MySQLi extension
- MySQL / MariaDB
- Apache with mod_rewrite
- Composer

### Run locally

Needs Docker (MySQL 8.4) and PHP with mysqli. From the repo root:

```bash
./bin/dev
```

Then open [http://127.0.0.1:8787/](http://127.0.0.1:8787/). Logged-out visitors see the marketing home; `/api-docs` is public. Log in as `localdev` / `LocalDev-12345`. The API listens on [http://127.0.0.1:8788/](http://127.0.0.1:8788/).

`bin/dev` copies `private/environment_variables.local.php` to the gitignored `private/environment_variables.php` if that file is missing, starts MySQL, applies `database/local-schema.sql` and `database/local-seed.sql`, and serves `ui/` with the PHP built-in server (extensionless routes via `ui/router.php`).

Ports: `KEEPLORE_UI_PORT` (default 8787), `KEEPLORE_API_PORT` (default 8788), `KEEPLORE_DB_PORT` (default 3306). Stop with Ctrl+C; `docker compose down` stops MySQL.

Android builds and publishing signed APK/AAB releases are described in
[`docs/android-release.md`](docs/android-release.md). Use
`gh secret set <name> --env android-release` to keep signing values in the
`android-release` environment and out of repository Actions secrets.

### Installation

```bash
# Install dependencies
composer install
cd private && composer install
cd ../api/private && composer install

# Configure environment
cp private/environment_variables_template.php private/environment_variables.php
# Edit with your DB credentials, SendGrid key, JWT secret, etc.

# Set up database (see docs/DATABASE_SCHEMA.md)

# Ensure logs/ and cache/ are writable
chmod 777 logs/ cache/
```

### Configuration

`private/environment_variables.php` defines:

| Constant | Purpose |
|---|---|
| `DB_SERVER`, `DB_USER`, `DB_PASS`, `DB_NAME` | Database connection |
| `SENDGRID_API_KEY` | Email delivery |
| `ARTIFACTS_API_KEY` | API authentication key |
| `JWT_SECRET` | JWT signing key |
| `ARTIFACTS_DOMAIN` | Application domain (`keeplore.app`) |
| `API_ORIGIN` | API domain for CORS |
| `APP_NAME` | Product name for emails and copy (`Keeplore`) |
| `APP_ENV` | `development` or `production` |

### Release health check

Configure release promotion to check `/api/health` on the API host (for example,
`https://api.keeplore.app/api/health`). `/health` on that host is an alias. A ready
schema returns HTTP 200 with `{"healthy":true}`; a missing required migration
column or table returns HTTP 503 with `{"healthy":false,"message":"..."}` so
promotion can roll back. The API root remains the discovery catalog.

The health check only resolves the required columns and tables using `SELECT ...
LIMIT 0`. It reads no account data and applies no migrations or backfills. Apply
the release's migrations separately before promoting, then retry health. When
code starts relying on a migration, add its columns and tables to
`private/release_health.php` in the same change and test health against the older
schema. This list checks schema availability, not column types, indexes or data
backfills; destructive and one-off `migrate-*.sql` scripts are never run by health.

### Running Tests

```bash
./vendor/bin/phpunit
```

The Android release workflow tests use Ruby with Psych and a JDK (17 or later).
GitHub Actions provides both. Locally, tests that need a missing tool are skipped.

Proposal integration tests use a disposable MySQL database per test. With a local MySQL
server available, run:

```bash
KEEPLORE_TEST_DB_HOST=127.0.0.1 KEEPLORE_TEST_DB_PORT=3306 \
  KEEPLORE_TEST_DB_USER=root vendor/bin/phpunit
```

Set `KEEPLORE_TEST_DB_PASSWORD` if needed. The test account needs permission to create and
drop databases prefixed `keeplore_test_`. Without `KEEPLORE_TEST_DB_HOST`, integration tests
are skipped; CI supplies MySQL and runs them. No application database credentials are used.

Before deploying proposal outcomes, apply
[`database/migrations/add-proposal-outcomes.sql`](database/migrations/add-proposal-outcomes.sql)
to the application database. It only creates the two proposal tables and can be rerun.

## Acknowledgments

The following LinkedIn Learning courses by Kevin Skoglund were very helpful in the development of this app: _PHP Essential Training_, _PHP with MySQL Essential Training: 1 The Basics_, and _PHP with MySQL Essential Training 2: Build a CMS_.
