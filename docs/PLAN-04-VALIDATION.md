# Plan 04 implementation and validation

Work is limited to Plan 04 backend services. Existing uncommitted Plan 03 work is
preserved. Historical migrations will not be edited.

## Prerequisite audit

Plans 01–03, the agreed ER diagram, `docs/AGENTS.md`, decisions, entities,
fixtures, security configuration, tests and PostgreSQL triggers are under review.
Fresh PostgreSQL execution passed on 2 December 2026 using a separately created
`restaurantmanager-plan04-validation` PostgreSQL 16 container, with no development
volume. Four databases were migrated from zero: `plan02_first_test`,
`plan02_second_test`, `plan03_identity_test`, and `plan04_business_test`.
Both Plan 02 databases were independently seeded. All four schema validations
passed. The unchanged prior suite passed: **102 tests, 765 assertions, zero
failures, errors or skips**, including committed multi-process identity races.
JUnit evidence: `var/plan04-baseline.xml` (generated, not source controlled).

Baseline command (environment variables as documented in INSTALL.md):

```powershell
php -d extension=pdo_pgsql bin/phpunit --log-junit var/plan04-baseline.xml
```

The trigger audit confirms that physical balances are written by application
code, not by triggers. Availability triggers lock dishes in ID order and compute
from direct physical stock minus reservations. Business mutations will share a
transaction-scoped advisory guard before aggregate/ingredient locks; this also
serializes concurrent recipe graph edits. No existing trigger or migration is
changed. Existing order and movement enum spellings will be retained.

The unchanged Plan 01 migration was additionally migrated up, down to zero, and
up again on `plan04_migration_test`; schema validation passed after re-apply.
No historical migration changes were present (`git diff --exit-code -- migrations`).

## Approved forward change: uncounted inventory lines

Feature 04.6 requires rejecting incomplete counts while accepting a real zero.
`InventoryItem.countedQuantity` and `inventory_item.counted_quantity` are currently
nonnullable. No existing value distinguishes these states.

The proposed change is exactly:

```sql
-- New forward migration; existing rows and historical migration are unchanged.
ALTER TABLE inventory_item ALTER COLUMN counted_quantity DROP NOT NULL;
```

Change the existing Doctrine column to `nullable: true` and its PHP property to
`?string $countedQuantity = null`. Null means uncounted, while `'0.000'` means a
completed zero count. The existing nonnegative check accepts NULL and continues
to reject negative numeric counts. No entity, relationship, sentinel or other
column is added. Rollback refuses while null counts remain, then restores NOT NULL.

The service will create expected-stock snapshots with null counts, require every
count before validation, and leave validated inventories immutable. Tests will
cover incomplete counts, zero counts, migration compatibility, and rollback.

The user explicitly approved this nullable-count change on 2 December 2026.
It will be applied as a new migration at feature 04.6. No other model change is
authorized by that approval.

## 04.1 — completed

`Decimal` validates plain decimal strings, performs exact addition/subtraction/
multiplication, retains 48 fractional guard digits for division, and applies
half-away-from-zero rounding only at storage boundaries. PostgreSQL precision
is checked after rounding. Quantities use (20,3), costs (20,8), MAD (20,2).
Positive inputs rounding to zero are rejected. Fractional pieces to .001 follow
the existing model. `UnitConverter` supports g/kg, ml/l and piece without changing
the canonical enum; incompatible dimensions are rejected. BCMath is now required
in production as well as development; no package versions changed.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Shared/Unit tests/Shared/Integration --colors=never --log-junit var/plan04-01.xml
# PASS: 89 tests, 126 assertions, including exact PostgreSQL round trips.
php -d extension=pdo_pgsql bin/phpunit tests/Auth/Unit tests/Auth/DataFixtures tests/Menu/DataFixtures tests/Stock/DataFixtures tests/Purchasing/DataFixtures tests/Order/DataFixtures tests/Shared/DataFixtures --colors=never
# PASS: 42 regression tests, 224 assertions, no skips.
composer validate --no-check-publish --strict
# PASS.
```

## 04.2 — completed

RecipeService manages ingredient definitions, direct preparation/dish recipes,
activation, metadata and pricing-rule validation. RecipeGraph rejects direct or
indirect cycles under the shared transaction guard. Association pairs are
reconciled in place; menu activation requires all three categories. Type/unit
changes and hard deletion are not exposed. Existing inactive ingredient references
may remain; new references are forbidden. Chef recipe reads exclude financial
fields. Snapshot history survives recipe/menu edits.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Menu/Unit tests/Menu/Integration --colors=never
# PASS: 54 tests, 270 assertions, no failures or skips.
php -d extension=pdo_pgsql bin/phpunit tests/Shared/Unit tests/Shared/Integration tests/Auth/Unit tests/Auth/DataFixtures tests/Menu/DataFixtures tests/Stock/DataFixtures tests/Purchasing/DataFixtures tests/Order/DataFixtures tests/Shared/DataFixtures --colors=never
# PASS: 135 regression tests, 456 assertions.
php -d extension=pdo_pgsql bin/console lint:container --env=test
# PASS.
```

The graph concurrency test uses two independent committed PostgreSQL processes,
verifies both wait on the exact advisory key, and proves one edit is accepted,
one rejected, the losing recipe is unchanged and the resulting graph is acyclic.
Other tests cover moved/deleted recipe-line triggers, blank and invalid recipes,
inactive behavior, unique constraints, actor authorization and immutable snapshots.
Initial infrastructure tests exposed Symfony removing unreferenced backend
services; explicit test-only service visibility fixed the real test wiring.

## 04.3 — completed

StockService is the sole application writer of physical balances. It records a
signed, source-validated movement and the balance in the same outer transaction.
StockMath values incoming purchase/production totals without early unit-price
rounding; decreases retain weighted-average unit cost. Positive inventory
adjustments use existing valuation, rejecting unknown valuation. An incoming
ledger receipt distinguishes known-free stock from an unknown default zero.
The Doctrine StockLedgerGuard rejects updates/deletions of recorded movements.

Reservation changes reconcile persisted active OrderIngredient ownership with
reserved balances, aggregate shared demand and require complete ingredient sets
per item. Reservation-only changes create no physical movement. Consumption and
release reject replay, terminal sources, duplicates and incomplete ownership;
consumption records exact source costs before currency rounding. Orchestrators
must flush terminal item status before handling another sibling item.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Stock/Unit tests/Stock/Integration --colors=never --testdox
# PASS: 63 tests, 296 assertions, no failures or skips.
php -d extension=pdo_pgsql bin/phpunit tests/Shared tests/Menu tests/Stock tests/Purchasing/DataFixtures tests/Order/DataFixtures tests/Auth/Unit tests/Auth/DataFixtures --colors=never --log-junit var/plan04-03.xml
# PASS before the last six edge cases: 246 tests, 969 assertions.
php -l src/Stock/Service/StockService.php
php -d extension=pdo_pgsql bin/console lint:container --env=test
# PASS.
```

Three synchronized, committed multi-process tests cover last-quantity competition,
different-ingredient shortages in a shared dish, and both missing ingredients
being restocked concurrently. They verify final availability, manual inactivity,
ledger reconciliation, no lost updates and no negative stock. Other focused tests
cover source quantity/value/ingredient mismatches, one failed ingredient rolling
back all writes, reservation ownership/replay, prepared-only consumption, precise
11-digit consumption cost, schema overflow and append-only mutation rejection.

## 04.4 — completed

PurchasingCatalogService registers/updates/deactivates suppliers and registers
local RAW products with dimension-checked canonical packages. Used products
cannot be remapped to another ingredient. There is no product activation column,
so product deactivation is not invented. Optional metadata and UNKNOWN allergens
survive edits, and no barcode or network access is required.

PurchaseService creates/reconciles DRAFT lines, captures package snapshots when
ORDERED, receives all lines atomically, and cancels unreceived purchases. Repeated
receipt raises AlreadyReceived. ReceivedPurchaseGuard protects received aggregates
and lines through Doctrine, including lazy-parent loading and status rewrites.
Dish-cost refresh will be integrated at 04.7 as specified in the plan.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Purchasing/Unit tests/Purchasing/Integration --colors=never --testdox
# PASS: 52 tests, 296 assertions before the additional precision regression.
php -d extension=pdo_pgsql bin/phpunit tests/Stock/Unit tests/Purchasing/Unit tests/Purchasing/Integration --colors=never
# PASS: 91 tests, 342 assertions (53 Purchasing tests + 38 Stock unit tests).
php -d extension=pdo_pgsql bin/phpunit tests/Shared tests/Menu tests/Stock tests/Purchasing tests/Order/DataFixtures tests/Auth/Unit tests/Auth/DataFixtures --colors=never --log-junit var/plan04-04.xml
# PASS: 307 tests, 1328 assertions, no failures or skips.
```

Tests exposed an actual history-guard defect: Doctrine stores backed enum scalars
and may replace original data before onFlush. The guard now initializes lazy
parents and obtains pre-change status from the change set. The focused ORM tests
cover line price/status/deletion/insertion and unloaded parent paths. Draft line
replacement now reconciles pairs instead of deleting/reinserting retained lines.
The receipt race accepts one caller and rejects the other, preserving exact WAC
and one movement per line. Fresh fixture loading and schema validation also pass
on the separate `plan04_migration_test` database with both history guards enabled.

An independent review found that a positive invoice could round to a zero cost
at numeric(20,8), e.g. 0.01 MAD for 1e9 base units. Incoming and weighted valuation
now reject positive value becoming zero; a true zero-value receipt remains valid.
The public receipt regression proves complete rollback and ORDERED state retained.
This is an explicit schema precision limit, not an unapproved schema change.

## 04.5 — completed

ProductionService scales direct requirements from planned quantity and standard
yield; preview is read-only and creates no reservation. Confirmation locks all
direct stock, deducts planned inputs, records one batch, and receives actual
output through StockService. Exact component cost products are summed, then batch
cost is rounded once at its eight-decimal storage boundary; output and WAC use
that stored total. Batch/output valuation underflow is rejected. Chef-facing
preview and confirmation DTOs contain no financial fields.

WasteService accepts a positive dimension-checked quantity and reason, deducting
only unreserved physical stock. Prepared waste consumes only that preparation.
ProductionHistoryGuard protects completed batch headers and movements; central
stock rejects late inputs and replayed output against a completed batch.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Stock/Unit/ProductionMathTest.php tests/Stock/Integration/ProductionManagementTest.php tests/Stock/Integration/ProductionConcurrencyTest.php --colors=never
# PASS: 49 tests, 300 assertions, no failures or skips.
php -d extension=pdo_pgsql bin/phpunit tests/Shared tests/Menu tests/Stock tests/Purchasing tests/Order/DataFixtures tests/Auth/Unit tests/Auth/DataFixtures --colors=never --log-junit var/plan04-05.xml
# PASS: 356 regression tests, 1628 assertions, no failures or skips.
```

Three synchronized races cover production versus waste, production versus a new
order reservation, and both operations encountering pre-reserved stock. Tests
assert no partial batch/order, exact ledger and reservation ownership, actual
yield WAC, nested physical preparations, 200 ml sauce waste without another raw
deduction, invalid yields/reasons/units, permissions and immutable batch history.

The agreed model has no production submission idempotency key: identical new
confirmations are legitimate distinct batches. A committed batch cannot be
re-applied. Preview is neither a reservation nor a guarantee; the future kitchen
interface must record completed batches promptly and handle confirmation failure.

## 04.6 — completed

The approved forward migration `Version20261202040000` makes counted quantity
nullable; it is the only agreed-model change. NULL is uncounted, zero is counted.
It was applied to all five disposable databases and schema validation passed on
each. On `plan04_migration_test`, rollback correctly refused a null probe line;
after explicitly resolving the disposable count, rollback and re-apply passed.
The unchanged historical migration was not edited. Fresh fixture reload passed.

InventoryService creates physical expected-stock snapshots, records nonnegative
counts, previews discrepancies and validates all lines before any adjustment.
Any movement at or after the snapshot timestamp, including net-zero changes,
requires refresh/recount. Snapshot quantity divergence is also rejected. Counts
below reservations roll back the whole inventory. Adjustments retain current
known valuation and provenance; zero discrepancies create no movement. Validated
inventories are immutable through services and Doctrine, including lazy children.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Stock/Integration/InventoryManagementTest.php tests/Stock/Integration/InventoryConcurrencyTest.php --colors=never
# PASS: 26 tests, 218 assertions, no failures or skips.
php -d extension=pdo_pgsql bin/phpunit tests/Stock/Integration/StockConcurrencyTest.php tests/Stock/Integration/InventoryManagementTest.php tests/Stock/Integration/InventoryConcurrencyTest.php --colors=never
# PASS: 29 tests, 282 assertions after correcting atomic historical test setup.
php -d extension=pdo_pgsql bin/phpunit tests/Shared tests/Menu tests/Stock tests/Purchasing tests/Order/DataFixtures tests/Auth/Unit tests/Auth/DataFixtures --colors=never --log-junit var/plan04-06.xml
# PASS: 382 regression tests, 1851 assertions, no failures or skips.
```

The new guard exposed two old concurrency fixtures that appended counted lines
after persisting a VALIDATED header. They now insert the complete historical
opening aggregate atomically; the immutable rule and test expectations remain.
Two inventory races prove one adjustment for duplicate validation and controlled
recount when waste precedes validation (or correctly ordered waste after it).

Timestamp precision remains one second in the agreed model. Same-second movement
is conservatively ambiguous, including a movement just before snapshot capture;
refresh/recount can therefore be required even when balances look unchanged.
Refresh explicitly replaces the DRAFT snapshot: expected quantities and snapshot
instant (`createdAt`) are refreshed together and all counts reset to NULL. Final
validated snapshots and counts never change. Counts/validation serialize under
the business guard; no long-running physical count holds a database transaction.

## 04.7 — completed

FoodCostCalculator preserves exact direct quantity×unit-cost sums; FoodCostService
uses actual physical-preparation valuation and last known costs at zero stock.
FoodCostEstimate explicitly distinguishes unknown from known-free. Because
Dish.cost is nonnullable, an unknown current estimate leaves the diagnostic cache
unchanged; callers must use the typed estimate, never present that cache as a
known current value. Formula pricing rejects unknown valuation.

RecipeService flushes recipe changes before synchronous cost refresh. Purchase
and production orchestrators refresh costs after stock valuation is posted, within
the same outer transaction. Only dishes directly using changed ingredients are
refreshed; raw price changes do not rewrite physically stocked prepared valuation.
PricingService exposes manager suggestion/approval, category application, manual
price/mode changes and fixture reconciliation. AUTOMATIC means eligible for
explicit manager approval. Cost refresh never changes approved selling prices.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Menu/Unit/FoodCostCalculatorTest.php tests/Menu/Unit/PricingCalculatorTest.php tests/Menu/Integration/CostingPricingTest.php --colors=never
# PASS: 61 feature tests, 226 assertions (37 unit + 24 integration).
php -d extension=pdo_pgsql bin/phpunit tests/Shared tests/Menu tests/Stock tests/Purchasing tests/Order/DataFixtures tests/Auth/Unit tests/Auth/DataFixtures --colors=never --log-junit var/plan04-07.xml
# PASS: 443 regression tests, 2073 assertions, no failures or skips.
php -d extension=pdo_pgsql bin/console lint:container --env=test
# PASS.
```

Tests cover 40 MAD at 60% → 100 MAD, ordinary and near-100% rounding boundaries
that fail if the stored eight-decimal dish cache is priced instead of the exact
sum, zero/negative margin outcomes, unknown/free valuation, category atomicity,
manual prices, manager permissions, purchase/recipe/actual-yield refresh and
unchanged historical served records. Independent review found no further defect.

## 04.8 — completed

OrderService locks active tables before opening their one active session. Existing
DRAFT/CONFIRMED statuses mean open; new sessions use CONFIRMED. Confirmed PENDING
dish/menu items snapshot names, approved prices and total direct requirements,
then reserve combined stock atomically. Each purchased menu has three unit-quantity
children; largest-remainder cent allocation uses standalone approved prices or
equal weights if all are zero. Menus add separate groups, bounded to 1000 groups
per operation to bound writes (not a total-order limit). Cached availability is
advisory; locked direct stock is authoritative.

OrderItemWorkflow enforces the kitchen transition matrix and role policy. Serving
consumes snapshot requirements once, records actual costs and releases ownership.
Pending cancellation releases only; preparing/ready cancellation requires a trusted
chef/manager decision, posting full used inputs as WASTE or releasing unused stock.
Menu children cannot be cancelled independently; a group with any served child
must be fulfilled. Closure checks all terminal items, complete menu fulfillment,
exact serving provenance and reservation ownership, allowing other orders' valid
reservations. Empty/all-cancelled orders use cancellation rather than a bill.
Operational DTOs expose no actual costs or nested entity references.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Order/Unit tests/Order/Integration --colors=never
# PASS: 96 tests, 448 assertions, no failures or skips.
php -d extension=pdo_pgsql bin/phpunit tests/Shared tests/Menu tests/Stock tests/Purchasing tests/Order tests/Auth/Unit tests/Auth/DataFixtures --colors=never --log-junit var/plan04-08.xml
# PASS: 539 regression tests, 2521 assertions, no failures or skips.
```

The gate caught duplicate cancellation being misclassified as kitchen authorization
failure; terminal transition validation now precedes state-specific authorization,
retaining every role check and unchanged test expectations. Three synchronized
races prove one active table session, last-portion reservation, and serving once.
Other tests cover price/recipe snapshots, combined menu shortages, cancellation
waste, permissions, lazy-child immutability and closed-order rejection.

The full service scenario covers purchase → actual-yield sauce production → menu
and standalone confirmation → preparation → serving → closure → 200 ml end-service
waste. It independently reconciles 215 MAD revenue (150 + 65), 5 MAD sold food
cost, 2.50 MAD separate waste, the stock ledger and no leftover reservations or
second raw-material deduction. BillCalculator integration follows in 04.9.
Partial prepared-input use, replacements/refunds after any menu child is served,
and editing confirmed quantities are intentionally unsupported by the agreed model.

## 04.9 — completed

BillCalculator returns immutable customer and manager-only financial projections
for CLOSED orders with complete serving snapshots. Standalone served lines use
saved unit prices; each fulfilled menu contributes its saved selling price once
and includes its three dish-name selections. Cancelled lines/groups are excluded.
Actual sold cost comes from SERVING movement quantity×unit-cost snapshots for
served lines, never rounded per-portion fields or current catalog values. WASTE
is separate. Exact cost is retained for reconciliation; final currency cost is
rounded once to MAD cents, then margin = revenue − final sold cost. Percentage is
signed at four decimals or NULL at zero revenue. This is gross food margin only.

```powershell
php -d extension=pdo_pgsql bin/phpunit tests/Order/Unit/BillMathTest.php tests/Order/Integration/BillCalculationTest.php tests/Order/Integration/ScenarioTest.php tests/Order/Integration/FixtureServiceSmokeTest.php --colors=never
# PASS: 31 tests, 253 assertions, no failures or skips.
```

Tests prove 150 + 65 = 215 MAD rather than double-counted menu revenue; actual
consumption beats rounded per-portion cost at a half-cent boundary; later receipt,
recipe, price, activation, production and waste changes preserve finalized bills.
Customer results contain no financial fields. Closed-table renumbering is blocked
to keep bill table labels stable without adding an unapproved snapshot column.
Derived bill totals retain arbitrary exact precision at two decimal places because
there is no stored bill-total column; stored unit prices retain numeric(20,2) limits.

The fixture smoke loads all actual Plan 02 fixtures on an opt-in disposable
database, receives tomatoes, produces sauce, sells an Italian menu plus pizza,
serves/closes a 180 MAD bill, then changes prepared WAC and declares 200 ml waste.
It independently audits physical ledger, reservation ownership, availability,
current estimates, approved prices and immutable financial results.

Future reporting convention: select closed bills by `closedAt` using the
Africa/Casablanca local business date. Convert local midnight and the next local
midnight independently to UTC, then query the half-open interval [start, end).
Do not assume a fixed UTC offset or 24-hour local day. Report waste separately by
movement date. Daily-report queries, dashboards, charts, payment/tax/PDF features
and all application interfaces remain deferred.

## Final delivery gate — 2 December 2026

The **complete suite passed: 629 tests, 3294 assertions**, in 2m04.939s, with
zero failures, errors, skips, warnings or deprecations. This includes all prior
identity HTTP/security/concurrency checks, deterministic fixture comparison and
every new service test. JUnit evidence is `var/plan04-full.xml`.

```powershell
php -d extension=pdo_pgsql bin/phpunit --colors=never --display-deprecations --display-phpunit-deprecations --log-junit var/plan04-full.xml
```

Counts parsed from that JUnit report (modules include their existing fixture tests):

| Module | Passed tests | Assertions | Failures | Errors | Skips |
| --- | ---: | ---: | ---: | ---: | ---: |
| Auth | 94 | 751 | 0 | 0 | 0 |
| Menu | 119 | 547 | 0 | 0 | 0 |
| Order | 127 | 691 | 0 | 0 | 0 |
| Purchasing | 54 | 315 | 0 | 0 | 0 |
| Shared | 93 | 150 | 0 | 0 | 0 |
| Stock | 142 | 840 | 0 | 0 | 0 |
| **Total** | **629** | **3294** | **0** | **0** | **0** |

Final architecture review consolidated the production-history lookup in
StockRepository. Its focused regression passed 30 tests/309 assertions and the
complete suite above was rerun afterward. An earlier complete run also passed
629 tests/3297 assertions; the three-assertion difference is the legitimate
winner-specific branch of a synchronized stock race, not removed assertions or
changed expectations. Final counts above are parsed from the delivered JUnit log.

An independently created `plan04_clean_test` database passed both migrations from
zero (144 SQL statements), deterministic fixture loading, schema validation and
the fixture-backed service smoke: **1 test, 77 assertions**. The standalone smoke
was rerun without PHPUnit's deprecated `--do-not-cache-result` option; the final
run has no deprecation. No application warning was suppressed.

```powershell
# APP_ENV=test; DATABASE_URL base selects plan04_clean_test via Doctrine's suffix.
php -d extension=pdo_pgsql bin/console doctrine:migrations:migrate --no-interaction
php -d extension=pdo_pgsql bin/console doctrine:fixtures:load --no-interaction
php -d extension=pdo_pgsql bin/console doctrine:schema:validate
php -d extension=pdo_pgsql bin/console doctrine:migrations:status --no-interaction
# BUSINESS_DATABASE_URL selects the same clean database for the smoke.
php -d extension=pdo_pgsql bin/phpunit tests/Order/Integration/FixtureServiceSmokeTest.php --colors=never --display-phpunit-deprecations --log-junit var/plan04-clean-smoke.xml
Get-Content -Raw tests/Shared/Support/stock_audit.sql | docker exec -i restaurantmanager-plan04-validation psql -U plan04 -d plan04_clean_test --set ON_ERROR_STOP=1 -t -A
```

The independent SQL audit returned zero for ledger balance mismatches, negative
or oversold stock, reservation ownership mismatches, availability mismatches,
current dish-cost mismatches, replayed requirements and leftover reservations.
Its recursive exact-numeric replay also found zero weighted-cost or historical
movement-cost snapshot mismatches across the entire fixture plus service history.

After verification, only the disposable validation container created for this task
was stopped/removed, after checking its original container ID. Generated JUnit
logs remain in `var/`. Development data and its Docker volumes were untouched;
the approved migration is supplied for normal application deployment, not applied
automatically to the development database.

Additional final gates:

| Check | Result |
| --- | --- |
| `doctrine:schema:validate` on clean PostgreSQL | Mapping valid; schema in sync |
| `doctrine:migrations:status` | 2 executed/available; 0 new/unavailable |
| Old migration up/down/up; new migration guarded down/up | PASS, disposable databases only |
| PHP `-l` across src/tests/migrations | 200 files passed |
| `lint:yaml config --parse-tags` | 26 YAML files passed |
| `lint:container` in test/dev/prod | PASS |
| `composer validate --no-check-publish --strict` | PASS; no package-version changes |
| `docker compose config --quiet` | PASS; Compose source unchanged |
| `git diff --check` | PASS |
| Existing `Version20261202010350.php` | Unchanged |
| Production route inventory after cache rebuild | Existing eight identity routes only |
| Additional static analyzer | None configured; none installed unnecessarily |

Production validation initially encountered a generated cache dating from before
the identity implementation. A local `cache:clear --env=prod --no-debug` rebuild
restored the eight identity routes; production container lint then passed against
the current source. No route/controller source change was needed. All destructive
database commands and the production cache rebuild selected disposable URLs;
development data was untouched.

## Reproduce the complete acceptance run

Run from the project root in a dedicated PowerShell terminal. The public
credentials below are only for this temporary local test server, which has no
development volume. If the container name already exists, choose a new name and
use it consistently rather than deleting an unknown container.

```powershell
docker run --rm -d --name restaurantmanager-plan04-validation `
  -e POSTGRES_USER=plan04 -e POSTGRES_PASSWORD=plan04_local_only `
  -e POSTGRES_DB=plan04_business_test -p 127.0.0.1::5432 postgres:16-alpine
docker exec restaurantmanager-plan04-validation pg_isready -U plan04 -d plan04_business_test
# Continue only after pg_isready reports accepting connections.
$plan04Port = (docker port restaurantmanager-plan04-validation 5432).Split(':')[-1]
foreach ($validationDatabase in @('plan02_first_test', 'plan02_second_test', 'plan03_identity_test', 'plan04_clean_test')) {
    docker exec restaurantmanager-plan04-validation createdb -U plan04 $validationDatabase
    if ($LASTEXITCODE -ne 0) { throw 'Test database creation failed' }
}
$env:APP_ENV = 'test'
$plan04Prefix = "postgresql://plan04:plan04_local_only@127.0.0.1:$plan04Port/"
foreach ($validationDatabase in @('plan02_first', 'plan02_second', 'plan03_identity', 'plan04_business', 'plan04_clean')) {
    $env:DATABASE_URL = "${plan04Prefix}${validationDatabase}?serverVersion=16&charset=utf8"
    php -d extension=pdo_pgsql bin/console doctrine:migrations:migrate --no-interaction
    if ($LASTEXITCODE -ne 0) { throw 'Test migration failed' }
    if ($validationDatabase -in @('plan02_first', 'plan02_second', 'plan04_clean')) {
        php -d extension=pdo_pgsql bin/console doctrine:fixtures:load --no-interaction
        if ($LASTEXITCODE -ne 0) { throw 'Disposable fixture load failed' }
    }
}
$env:DATABASE_URL = "${plan04Prefix}plan02_first?serverVersion=16&charset=utf8"
$env:FIXTURE_DATABASE_TESTS = '1'
$env:FIXTURE_COMPARISON_DATABASE_URL = "${plan04Prefix}plan02_second_test?serverVersion=16&charset=utf8"
$env:IDENTITY_DATABASE_TESTS = '1'
$env:IDENTITY_DATABASE_URL = "${plan04Prefix}plan03_identity?serverVersion=16&charset=utf8"
$env:BUSINESS_DATABASE_TESTS = '1'
$env:BUSINESS_DATABASE_URL = "${plan04Prefix}plan04_business?serverVersion=16&charset=utf8"
php -d extension=pdo_pgsql bin/phpunit --colors=never --display-deprecations --display-phpunit-deprecations --log-junit var/plan04-full.xml
if ($LASTEXITCODE -ne 0) { throw 'Complete suite failed' }
$env:BUSINESS_DATABASE_URL = "${plan04Prefix}plan04_clean?serverVersion=16&charset=utf8"
php -d extension=pdo_pgsql bin/phpunit tests/Order/Integration/FixtureServiceSmokeTest.php --colors=never --log-junit var/plan04-clean-smoke.xml
if ($LASTEXITCODE -ne 0) { throw 'Clean database smoke failed' }
Get-Content -Raw tests/Shared/Support/stock_audit.sql | docker exec -i restaurantmanager-plan04-validation psql -U plan04 -d plan04_clean_test --set ON_ERROR_STOP=1 -t -A
# Remove only the temporary server created by this block, after reviewing evidence.
docker stop restaurantmanager-plan04-validation
```

Doctrine appends `_test` to base URLs in test mode; only the direct fixture
comparison URL already includes it. All database reset tests assert their actual
database name and driver before mutation. The fixture smoke additionally permits
only `plan04_business_test` or `plan04_clean_test`. No live SMTP or food API is used.

## Changed implementation areas and public contracts

- Shared exact arithmetic, units, transaction/lock utilities, capability enum and
  focused business exceptions; Auth adds BusinessPolicy and its role-matrix test.
- Menu adds recipe/menu management, graph checks, lock-aware queries, exact food
  estimates and explicit pricing approval. Public entry points are RecipeService,
  MenuService and PricingService.
- Purchasing adds local catalog operations, purchase lifecycle/math, provenance
  queries and received-history protection. Entry points are
  PurchasingCatalogService and PurchaseService.
- Stock adds the central internal ledger/reservation writer, production/waste/
  inventory operations, calculations, safe DTOs, queries and audit guards. Public
  entry points are ProductionService, WasteService and InventoryService;
  StockService requires an existing authorized transaction.
- Order adds operational/bill DTOs, order creation/confirmation/closure, kitchen
  transitions, menu revenue allocation, snapshot queries and history protection.
  Entry points are OrderService, OrderItemWorkflow and BillCalculator.
- Persistence changes only InventoryItem nullable count and the approved new
  `Version20261202040000` migration. Historical migrations, entities, enums and
  PostgreSQL availability functions retain the agreed model otherwise.
- Tests mirror feature modules and add synchronized PostgreSQL workers plus an
  independent SQL audit. Composer promotes BCMath to a production requirement;
  test service visibility, INSTALL.md, BUSINESS-SERVICES.md, DECISIONS.md and this
  report are updated. `.gitignore` includes this report for review.

Detailed input, error and permission mapping is in
[BUSINESS-SERVICES.md](../BUSINESS-SERVICES.md). Existing uncommitted Plan 03 work
was preserved. No application business controller, frontend, dashboard, OFF
integration, payment/tax/PDF feature, Docker delivery automation or Plan 05 work
was implemented.

## Remaining explicit model limits

- Business writes serialize under one advisory guard: correct at initial
  restaurant scale, with a deliberate throughput tradeoff and controlled retry
  errors. Unsupported direct SQL writes do not participate in this contract.
- Production preview has no reservation; the model has no client submission
  idempotency key. Distinct new confirmations remain distinct physical batches.
- Inventory has second-precision snapshots; ambiguous same-second movements need
  refresh/recount. Draft refresh replaces the snapshot and resets all counts.
- Unknown costs remain explicit typed results; the nonnullable diagnostic dish
  cache cannot represent unknown. Positive valuation underflow is rejected at
  existing eight-decimal schema precision rather than treated as free stock.
- No product activation flag, partial delivery, partial prepared-input usage,
  partial menu refund after a served child, exceptional replacement workflow or
  confirmed quantity editing is invented. Use supported deactivation/cancellation
  and re-addition paths; future model changes require approval.
- Theoretical never-produced preparation estimates, daily reports and interfaces
  remain deferred. There are no unresolved implementation/test failures in Plan 04.

Plan 04 is complete. Stop here; Plan 05 requires a separate user instruction.
