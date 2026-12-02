# Plan 02 fixtures and validation

Run commands from the directory containing `bin/console`. Use the locked
development dependencies (`composer install`), PostgreSQL 16, `pdo_pgsql` and
`ext-bcmath`. The fixtures have no runtime network dependency.

## Files and dependency order

Each fixture uses stable named references. `DependentFixtureInterface` enforces
the following dependencies; independent roots may load in a different order:

| Module | Created source files | Depends on |
| --- | --- | --- |
| Auth | `src/Auth/DataFixtures/UserFixtures.php` | Symfony password hasher |
| Menu | `src/Menu/DataFixtures/IngredientFixtures.php` | None; defines raw ingredients and component recipes |
| Menu | `src/Menu/DataFixtures/PricingRuleFixtures.php` | None |
| Purchasing | `src/Purchasing/DataFixtures/SupplierFixtures.php` | None |
| Purchasing | `src/Purchasing/DataFixtures/PurchasedProductFixtures.php` | Ingredient definitions |
| Purchasing | `src/Purchasing/DataFixtures/PurchaseFixtures.php` | Suppliers and products |
| Stock | `src/Stock/DataFixtures/PurchaseStockFixtures.php` | Users and purchases |
| Stock | `src/Stock/DataFixtures/ProductionFixtures.php` | Received stock; bouillon before sauce |
| Menu | `src/Menu/DataFixtures/DishFixtures.php` | Production/final ingredient costs and pricing rules |
| Menu | `src/Menu/DataFixtures/MenuFixtures.php` | Dishes |
| Order | `src/Order/DataFixtures/RestaurantTableFixtures.php` | None |
| Shared | `src/Shared/DataFixtures/FixtureDecimal.php` | BCMath; fixture-only decimal helper |

Acceptance support and tests are in:

- `tests/Auth/DataFixtures/UserFixturesTest.php`
- `tests/Menu/DataFixtures/MenuFixturesTest.php`
- `tests/Purchasing/DataFixtures/PurchaseFixturesTest.php`
- `tests/Stock/DataFixtures/StockFixturesTest.php`
- `tests/Order/DataFixtures/RestaurantTableFixturesTest.php`
- `tests/Shared/DataFixtures/FixtureDatabaseTestCase.php`
- `tests/Shared/DataFixtures/BusinessSnapshot.php`
- `tests/Shared/DataFixtures/ReproducibilityTest.php`

Dependency/configuration changes: `composer.json`, `composer.lock`,
`config/bundles.php`, `config/services.yaml` and `symfony.lock`. Fixture services
are excluded from production discovery. `.gitignore` now permits tracking
`docs/DECISIONS.md`; installation instructions are in `INSTALL.md`.

## Initial dataset

| Dataset | Count |
| --- | ---: |
| Active demo users | 3 |
| Pricing rules | 3: starter 65%, main course 60%, dessert 70% |
| Ingredients | 50: 42 RAW, 8 PREPARED |
| Prepared component lines | 39 |
| Dishes | 20: 6 starters, 10 main courses, 4 desserts |
| Dish ingredient lines | 95 |
| Manual / automatic dish prices | 6 / 14 |
| Composed menus / selectable dish links | 3 / 18 |
| Menus with all choices active and stock-available | 2 |
| Active fictional suppliers | 4 |
| Manually registered raw products | 45: 42 standard, 3 alternate formats |
| Purchases | 8: 7 received, 1 ordered |
| Purchase lines | 46: 45 received, 1 ordered |
| Production batches | 9 across all 8 prepared ingredients |
| Stock movements | 101: 45 PURCHASE, 46 PRODUCTION_INPUT, 9 PRODUCTION_OUTPUT, 1 WASTE |
| Active restaurant tables / seats | 15 / 60 |
| Stock-available / stock-unavailable dishes | 18 / 2 |
| Manager-inactive dishes | 1, with sufficient physical stock |
| Currently orderable dishes (active and available) | 17 |
| Orders, invitations, bills, inventory counts, reservations | 0 |

All business values are explicit and fixed. French display content uses MAD
prices and canonical g/ml/piece quantities; timestamps are UTC. Users precede
receipts on 30 November 2026; production and dish pricing occur on 1 December.
The outstanding fish purchase is dated 2 December. Images, barcodes and API
metadata are null. Allergen status remains `UNKNOWN`, with null lists.

The eight preparations are bouillon, tomato sauce, béchamel, pizza dough,
vinaigrette, mashed potato, chocolate ganache and basil/walnut pesto. Tomato
sauce batches plan 5000/2500 ml and actually yield 4500/2400 ml. A recorded
200 ml spill leaves 6700 ml of sauce. Sauce production consumes stocked bouillon
without consuming its raw components again.

The fish has only 100 g against a 180 g portion; its pending purchase adds no
stock. The pesto trial batch has 60 g against an 80 g portion. The risotto is
manager-inactive while its trigger-derived availability remains true.

## Demo credentials

These public credentials are for local development and challenge evaluation
only. Password hashes are generated through Symfony, never stored as plaintext.

| Email | Password | Existing stored role | Future security role equivalent |
| --- | --- | --- | --- |
| manager@restaurant.test | Manager123! | MANAGER | ROLE_MANAGER |
| chef@restaurant.test | Chef123! | CHEF | ROLE_CHEF |
| waiter@restaurant.test | Waiter123! | WAITER | ROLE_WAITER |

At the Plan 02 delivery, User was a persistence entity without Symfony's password
interface and fixtures used an approved adapter. Plan 03 now implements Symfony's
interfaces on the same User entity and removes that adapter; fixtures and their
tests use the real user directly. The credentials and fixture dataset above
remain unchanged. See [IDENTITY.md](IDENTITY.md) for the authentication backend.

## Loading on a disposable database

After explicitly selecting a disposable database with `DATABASE_URL`:

```sh
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:fixtures:load --no-interaction
php bin/console doctrine:schema:validate
```

The manual fixture command purges the selected database. Never execute it against
existing development data without approval or against production. Do not use
`--append` as a reload strategy. The Docker demo now loads fixtures automatically
only after migrations and a check that every mapped domain table is empty. It
uses transactional inserts without a purge, and skips loading if any domain data
exists. See [INSTALL.md](INSTALL.md) for the one-command startup and the
`LOAD_DEMO_FIXTURES=0` opt-out.

For the current Windows host, `pdo_pgsql` is installed but not enabled in CLI
php.ini. The following example enables it per process and uses a separate
temporary PostgreSQL container, without mounting the development volume:

```powershell
docker run --rm -d --name restaurantmanager-plan02-validation `
  -e POSTGRES_USER=fixture -e POSTGRES_PASSWORD=fixture_local_only `
  -e POSTGRES_DB=plan02_first_test -p 127.0.0.1::5432 postgres:16-alpine
docker exec restaurantmanager-plan02-validation pg_isready -U fixture -d plan02_first_test
# Continue once pg_isready reports accepting connections.
docker exec restaurantmanager-plan02-validation createdb -U fixture plan02_second_test
$fixturePort = (docker port restaurantmanager-plan02-validation 5432).Split(':')[-1]
$previousDatabaseUrl = $env:DATABASE_URL
$previousAppEnv = $env:APP_ENV
$env:APP_ENV = 'test'

foreach ($fixtureDatabase in @('plan02_first', 'plan02_second')) {
    # Doctrine adds _test automatically in the test environment.
    $env:DATABASE_URL = "postgresql://fixture:fixture_local_only@127.0.0.1:$fixturePort/${fixtureDatabase}?serverVersion=16&charset=utf8"
    php -d extension=pdo_pgsql bin/console doctrine:migrations:migrate --no-interaction
    if ($LASTEXITCODE -ne 0) { throw 'Migration failed' }
    php -d extension=pdo_pgsql bin/console doctrine:fixtures:load --no-interaction
    if ($LASTEXITCODE -ne 0) { throw 'Fixture load failed' }
    php -d extension=pdo_pgsql bin/console doctrine:schema:validate
    if ($LASTEXITCODE -ne 0) { throw 'Schema validation failed' }
}

$env:DATABASE_URL = "postgresql://fixture:fixture_local_only@127.0.0.1:$fixturePort/plan02_first?serverVersion=16&charset=utf8"
$env:FIXTURE_DATABASE_TESTS = '1'
# This direct DBAL connection uses the actual database name including _test.
$env:FIXTURE_COMPARISON_DATABASE_URL = "postgresql://fixture:fixture_local_only@127.0.0.1:$fixturePort/plan02_second_test?serverVersion=16&charset=utf8"
php -d extension=pdo_pgsql bin/phpunit --testdox

# Cleanup only this disposable validation container; it was created with --rm.
docker stop restaurantmanager-plan02-validation
$env:DATABASE_URL = $previousDatabaseUrl
$env:APP_ENV = $previousAppEnv
Remove-Item Env:FIXTURE_DATABASE_TESTS, Env:FIXTURE_COMPARISON_DATABASE_URL
```

Acceptance tests do not load or purge data. They require `FIXTURE_DATABASE_TESTS=1`
and preloaded PostgreSQL databases named `plan02_*_test`. Each test rolls back its
transaction, including trigger probes. Without opt-in, they skip. Fixture loading
is a separate explicit operation.

## Validation results — 2 December 2026

Validated with PHP 8.4.28, PostgreSQL 16 (Docker), Doctrine ORM 3.8 and PHPUnit
13.4.8. Both disposable test databases were created independently, migrated using
the unchanged Plan 01 migration and seeded through the console fixture command.

| Acceptance check | Result |
| --- | --- |
| Users active, roles correct, all three passwords verify; wrong passwords rejected | PASS |
| Required counts, category distribution, 15 active tables and 60 covers | PASS |
| Positive canonical quantities/yields, valid recipes, no duplicates or cycles | PASS |
| All raw ingredients have manual products; no prepared product links or fabricated API metadata | PASS |
| Exactly one receipt per received line; pending purchase changes no stock | PASS |
| Purchase, production and waste quantities reconcile with every ingredient balance | PASS |
| Every historical running balance is nonnegative; all reservations zero | PASS |
| Independent PostgreSQL numeric replay matches weighted-average costs and movement snapshots | PASS |
| Production component use, actual yield costs and prepared-only consumption | PASS |
| Dish costs, automatic prices and six manual overrides | PASS |
| Available/unavailable dishes, orderable menus, manager inactivity preserved | PASS |
| Triggers react to reservations, replenishment and recipe quantity edits | PASS |
| Prepared availability depends on physical prepared stock when raw flour is exhausted | PASS |
| Every business column across all 22 domain tables matches across databases | PASS |
| Generated IDs and password salts may differ without changing business data | PASS |
| `doctrine:schema:validate` on both disposable databases | PASS |
| PHP syntax; development, test and production container wiring | PASS |
| `composer validate --no-check-publish --strict` | PASS |

Final acceptance run: **10 tests, 126 assertions, no failures or skips**. The
second disposable database was also reloaded after restarting its identity
sequences at 10001; ingredients had IDs 10001–10050, and the business comparison
still passed despite different password salts.

Unqualified `composer validate --strict` additionally checks package publication
metadata and reports the pre-existing missing `name` and `description` fields.
Project validation with `--no-check-publish` passes; unrelated metadata was not
changed.

The disposable validation container was removed after verification. Existing
development data was neither purged nor seeded. Domain entities, enums and
migrations were not modified. Plan 02 ends here.
