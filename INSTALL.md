# Set up the Plan 01 database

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

For a rollback check, use a disposable database with Plan 01 as its only applied migration. The first command drops its 22 domain tables and their data.

```sh
php bin/console doctrine:migrations:migrate prev
php bin/console doctrine:migrations:migrate
php bin/console doctrine:schema:validate
```
