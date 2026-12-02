# Application, database and demonstration data

## Run the whole demo with one Docker command

Install Docker Desktop with the Linux engine and Docker Compose. From the
`RestaurantManager` directory containing `compose.yaml`, run:

```sh
docker compose up --build -d --wait --remove-orphans
```

This builds `maison-restaurant:1.0` and starts Apache/PHP, PostgreSQL 16 and one
Mailpit service. `--wait` waits for application health; `--remove-orphans` also
removes the old duplicate `mailpit` container from earlier Compose configurations.
Host PHP, Composer and Node are not needed. The first build downloads dependencies
and frontend packages; subsequent starts use the assets baked into the image.

- Application: http://localhost:8080/auth/login
- Mailpit inbox: http://localhost:8025

| Role | Email | Password |
| --- | --- | --- |
| Manager | manager@restaurant.test | Manager123! |
| Chef | chef@restaurant.test | Chef123! |
| Waiter | waiter@restaurant.test | Waiter123! |

On application startup, `docker/initialize.php` uses Symfony's actual database
connection to wait for authenticated PostgreSQL access, apply all pending
migrations and inspect every mapped domain table. With `LOAD_DEMO_FIXTURES=1`
(the Compose default), it loads all existing fixtures only when **all domain
tables are empty**. An already-migrated empty database can therefore recover on
the next start. Fixture inserts run in Doctrine's transaction without any purge.
If any domain row exists, startup preserves the data and skips fixtures. It never
tries to complete a partially populated dataset by appending demo records.
An initialization error stops startup before Apache starts.

This is a local demonstration image: it uses `APP_ENV=dev`, `APP_DEBUG=0` and
includes the locked development dependencies because fixtures are only registered
in dev/test. Keep the public demo credentials out of a production installation.
For a database without demo data, set `LOAD_DEMO_FIXTURES=0` in your terminal
before running the same command (`$env:LOAD_DEMO_FIXTURES = '0'` in PowerShell).

### Existing database volumes and credentials

The default database credentials are `app` / `!ChangeMe!`, database `app`, matching
the original Compose volume. `POSTGRES_USER`, `POSTGRES_PASSWORD` and `POSTGRES_DB`
configure both the database service and the app's container connection string.
The app uses the internal address `database:5432`; it does not use the host's
`DATABASE_URL` or published PostgreSQL port.

PostgreSQL applies its initialization variables only to a **new volume**. Editing
`POSTGRES_PASSWORD` does not change the password already stored in an existing
volume. If authentication fails, restore the credentials that created that volume;
do not remove a volume containing data you need. The earlier `app` password
configuration failed for this reason. On this machine, the original password was
verified before updating the setup.

### Daily commands

```sh
docker compose ps
docker compose logs --tail=100 app
docker compose exec app php bin/console doctrine:migrations:status
docker compose exec app php bin/console doctrine:schema:validate
docker compose down
```

`down` preserves the named `database_data` volume. Run the startup command again
to resume; pending migrations apply and existing data is preserved. Do not add
`--volumes` unless you deliberately want to delete that project's database.
The image contains the application source; rebuild after source or asset changes.
Custom CLI commands (`docker compose run --rm app php ...`) execute directly;
automatic database initialization runs when starting Apache.

If ports are occupied, choose different published ports in PowerShell:

```powershell
$env:APP_PORT = '8081'
$env:MAILPIT_PORT = '8026'
docker compose up --build -d --wait --remove-orphans
```

Invitation URLs follow `http://localhost:<APP_PORT>`. The default override file
publishes PostgreSQL and SMTP on dynamic loopback ports for optional host tools:
`docker compose port database 5432` and `docker compose port mailer 1025`.
The base `compose.yaml` alone also runs the complete app; it only publishes the
application and Mailpit web ports.

### Docker validation

Verified on 2 December 2026 with a separate Compose project and disposable volume:

- Image build, Composer platform requirements, shell/PHP/Apache configuration,
  both Compose configurations and database schema validation passed.
- A fresh start applied both migrations and loaded 3 users, 50 ingredients,
  20 dishes, 15 restaurant tables and 101 stock movements.
- All three roles authenticated; 28 application pages and all 31 compiled assets
  returned HTTP 200. An invitation reached local Mailpit with the correct URL.
- Recreating the app preserved a fingerprint of every row in all 22 domain
  tables, including a deliberate change to a restaurant table's capacity.
- Already-migrated empty databases recovered; partially populated databases
  skipped fixtures. Fixture opt-out, invalid credentials and the production
  fixture guard behaved as documented.

The existing PHPUnit suite was not rerun for these Docker changes. No migrations,
domain entities, business services or fixture definitions were changed.

## Maison frontend (Plan 05)

For browser routes, role workflows and the manual acceptance checklist, see
[MANUAL-TESTING.md](MANUAL-TESTING.md). The remaining startup instructions below
describe the alternative host-PHP workflow and historical acceptance setups,
including isolated test databases. Plan 05 uses the
existing Twig/Forms/AssetMapper/Stimulus/Turbo stack, local assets and system
font fallbacks; it adds no frontend dependency or Node server.

After configuring a migrated database and Mailpit as described in that guide:

~~~powershell
php -d extension=pdo_pgsql bin/console importmap:install
php -d extension=pdo_pgsql bin/console cache:clear
php -d extension=pdo_pgsql -d variables_order=EGPCS -S 127.0.0.1:8000 -t public
~~~

Open http://127.0.0.1:8000/auth/login. The application redirects authenticated
managers to /gestion, chefs to /cuisine and waiters to /salle.
On this Windows PHP installation, variables_order=EGPCS is needed for web
requests to honor terminal environment variables. Production uses HTTPS and a
fresh non-debug cache. After source changes, rebuild any compiled asset manifest:

~~~powershell
php -d extension=pdo_pgsql bin/console cache:clear --env=prod --no-debug
php -d extension=pdo_pgsql bin/console asset-map:compile --env=prod --no-debug
~~~

No database initialization, migration, fixture load or schema change was
performed in Plan 05. The owner retained database setup and workflow validation.
No automated tests were added, changed or rerun in this phase.

Run these commands from the directory containing `bin/console`. Install the locked Composer dependencies and enable `pdo_pgsql` for the PHP CLI. Use PostgreSQL 16 or the project's Compose database.

Plan 04 business services also require BCMath in **production**, enforced by
Composer's `ext-bcmath` requirement. Keep money/quantity inputs as decimal strings.
The current acceptance tooling uses PHP 8.4.28 and PHPUnit 13.4.8.

```sh
docker compose up -d database
docker compose port database 5432
```

Point `DATABASE_URL` in your environment or ignored `.env.local` file at your development database. Use the published port from Compose, the configured database name and credentials, and the matching `serverVersion`. Check the database name in migration status before applying changes.

```sh
php bin/console doctrine:migrations:status
php bin/console doctrine:migrations:migrate --dry-run
php bin/console doctrine:migrations:migrate
php bin/console doctrine:schema:validate
```

## Identity backend (Plan 03)

See [IDENTITY.md](IDENTITY.md) for the implemented HTTP/CSRF contracts, permission
matrix, security decisions, test results and limitations. Those backend form
POSTs and JSON responses remain available. Plan 05 adds HTML login and invitation
pages when the request explicitly accepts text/html, while application/json or
requests without an Accept header retain the existing JSON contracts.

For an installation without any existing manager, explicitly bootstrap one:

```powershell
$env:APP_ENV = 'prod'
$env:APP_DEBUG = '0'
php bin/console app:create-manager manager@example.com --first-name=Nadia --last-name=Bennani
```

Enter and confirm the password in the hidden terminal prompts. Passwords require
12–128 characters. Visible fallback and noninteractive execution are refused.
There is no password command-line argument. Any existing manager, including an
inactive one, blocks this first-manager command. It never overwrites or promotes
an employee. Do not load demonstration fixtures in production.

Configure a deployment-specific APP_SECRET, DATABASE_URL, MAILER_DSN, MAILER_FROM
and HTTPS DEFAULT_URI in environment variables or ignored local/secret
configuration. Secure session cookies are mandatory in production. Configure
trusted proxies only for actual infrastructure.

Local mail uses the existing Mailpit service:

```sh
docker compose up -d mailer
docker compose port mailer 1025
docker compose port mailer 8025
```

Set MAILER_DSN to `smtp://127.0.0.1:<published SMTP port>` in ignored local
configuration and open the published 8025 port to inspect mail. Set MAILER_FROM
to an appropriate sender and DEFAULT_URI to the trusted application origin/base
URL, independent of HTTP Host headers. Tests override mail with null transport
and capture; production needs a real SMTP transport. Invitation mail is sent
synchronously after its database transaction commits. SMTP failure returns 503
with a persisted invitation ID; managers can resend or revoke.

The current unique email index protects canonical application writes. Before
deploying over independently populated data, audit canonical spelling and
collisions using read-only PostgreSQL queries:

```sql
SELECT count(*) AS noncanonical_accounts
FROM app_user
WHERE email <> lower(btrim(email)) OR email !~ '^[!-~]+$';

SELECT lower(btrim(email)) AS normalized_email, count(*)
FROM app_user
GROUP BY lower(btrim(email))
HAVING count(*) > 1;
```

Resolve any results explicitly; no automatic data rewrite or migration was
introduced. Account imports must trim/lowercase the full ASCII address.

### Disposable identity test setup

The following creates a separate database container without the development
volume. It never resets existing development data:

```powershell
docker run --rm -d --name restaurantmanager-plan03-validation `
  -e POSTGRES_USER=identity -e POSTGRES_PASSWORD=identity_local_only `
  -e POSTGRES_DB=plan03_identity_test -p 127.0.0.1::5432 postgres:16-alpine
docker exec restaurantmanager-plan03-validation pg_isready -U identity -d plan03_identity_test
# Continue after PostgreSQL reports accepting connections.
$identityPort = (docker port restaurantmanager-plan03-validation 5432).Split(':')[-1]
$env:APP_ENV = 'test'
$env:DATABASE_URL = "postgresql://identity:identity_local_only@127.0.0.1:$identityPort/plan03_identity?serverVersion=16&charset=utf8"
# Doctrine appends _test to the base database name.
php -d extension=pdo_pgsql bin/console doctrine:migrations:migrate --no-interaction
$env:IDENTITY_DATABASE_TESTS = '1'
php -d extension=pdo_pgsql bin/phpunit tests/Auth/Unit tests/Auth/Integration tests/Auth/Functional
# After verification, remove only this disposable container:
docker stop restaurantmanager-plan03-validation
```

Run in a dedicated terminal or restore environment variables afterwards. New
identity tests reset all domain data only after verifying PostgreSQL and the
actual `plan03_*_test` name. Without opt-in they skip.

To run the full suite, also prepare the two independent Plan 02 fixture databases
as documented in [FIXTURES.md](FIXTURES.md), and set:

- DATABASE_URL to the Plan 02 first database base URL (Doctrine appends _test).
- FIXTURE_DATABASE_TESTS=1 and FIXTURE_COMPARISON_DATABASE_URL to the actual second
  seeded database URL including _test.
- IDENTITY_DATABASE_TESTS=1 and IDENTITY_DATABASE_URL to the Plan 03 database base
  URL, without the automatic _test suffix.

Then execute `php -d extension=pdo_pgsql bin/phpunit`. Identity tests temporarily
select their isolated database and restore the fixture environment afterwards.
No opt-in database test should be skipped in an acceptance run.

### Plan 04 business acceptance database

Business tests require a fourth, separate database named `plan04_*_test` and
explicit opt-in. They commit real transactions, reset only this guarded database,
and run synchronized multi-process races. Never point these commands at a
development database. Use the same disposable PostgreSQL container created for
acceptance and create a dedicated database, without mounting development volumes:

```powershell
# Replace the container/user with those of your disposable acceptance server.
docker exec restaurantmanager-plan04-validation createdb -U plan04 plan04_business_test
$env:BUSINESS_DATABASE_TESTS = '1'
# Base URL omits _test because Doctrine appends it in APP_ENV=test.
$env:BUSINESS_DATABASE_URL = 'postgresql://<test-user>:<test-password>@127.0.0.1:<test-port>/plan04_business?serverVersion=16&charset=utf8'
$env:APP_ENV = 'test'
$env:DATABASE_URL = $env:BUSINESS_DATABASE_URL
php -d extension=pdo_pgsql bin/console doctrine:migrations:migrate --no-interaction
php -d extension=pdo_pgsql bin/console doctrine:schema:validate
```

The approved forward migration makes `InventoryItem.countedQuantity` nullable:
NULL means uncounted; zero is an explicit physical count. Rollback refuses while
null lines remain. Resolve counts explicitly; never replace unknown counts with
zero to satisfy rollback.

For a complete suite, preserve the separate fixture/identity URLs and flags from
the preceding section, set `DATABASE_URL` to the first seeded Plan 02 base URL,
and retain both business variables above. Business and identity tests temporarily
select their own guarded databases and restore the fixture environment afterward.

```powershell
php -d extension=pdo_pgsql bin/phpunit --colors=never --log-junit var/plan04-full.xml
```

See [BUSINESS-SERVICES.md](BUSINESS-SERVICES.md) for contracts and permissions and
[the Plan 04 validation report](docs/PLAN-04-VALIDATION.md) for feature gates,
exact commands, concurrency coverage and documented model limitations. No business
controllers, interfaces, dashboards or external food API calls are required.

## Demonstration fixtures (Plan 02)

For Plan 02, install development dependencies with `composer install` and enable
`ext-bcmath` in addition to `pdo_pgsql`. Fixtures are registered only in `dev` and
`test`. Select a disposable database before loading them:

```sh
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:fixtures:load --no-interaction
php bin/console doctrine:schema:validate
```

`doctrine:fixtures:load` purges the selected database by default. Never run it
against existing development data without explicit approval. Do not use `--append`
to reload this dataset. Docker's automatic startup path above uses a separate
empty-domain-table check and never purges data.

See [FIXTURES.md](FIXTURES.md) for disposable PostgreSQL validation commands,
dataset counts, fixture dependencies, demo credentials and acceptance results.

For a rollback check, use a disposable database with Plan 01 as its only applied migration. The first command drops its 22 domain tables and their data.

```sh
php bin/console doctrine:migrations:migrate prev
php bin/console doctrine:migrations:migrate
php bin/console doctrine:schema:validate
```
