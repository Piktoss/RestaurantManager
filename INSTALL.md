# Database and demonstration data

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
to reload this dataset. No fixtures run automatically at startup.

See [FIXTURES.md](FIXTURES.md) for disposable PostgreSQL validation commands,
dataset counts, fixture dependencies, demo credentials and acceptance results.

For a rollback check, use a disposable database with Plan 01 as its only applied migration. The first command drops its 22 domain tables and their data.

```sh
php bin/console doctrine:migrations:migrate prev
php bin/console doctrine:migrations:migrate
php bin/console doctrine:schema:validate
```
