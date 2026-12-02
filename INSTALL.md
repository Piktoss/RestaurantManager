# Database and demonstration data

Run these commands from the directory containing `bin/console`. Install the locked Composer dependencies and enable `pdo_pgsql` for the PHP CLI. Use PostgreSQL 16 or the project's Compose database.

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
