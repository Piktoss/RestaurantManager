# Business services (Plan 04)

Service entry points accept a **trusted authenticated User** and persisted record
identifiers, never request-supplied actors. Future HTTP adapters must resolve the
actor through Symfony Security. No business HTTP routes or interfaces are part of
this phase. Decimal arguments and results are strings; canonical units are g,
ml and piece. See `docs/PLAN-04-VALIDATION.md` for execution evidence.

## Transactions and concurrency

`BusinessTransaction` opens one PostgreSQL READ COMMITTED transaction, obtains
`pg_advisory_xact_lock(33705, 1)`, reloads and locks the persisted actor, and checks
the capability. Aggregate rows and ingredient rows are then locked and refreshed;
ingredient sets are sorted by ID. The shared guard serializes business mutations,
including graph edits and changes affecting the same availability trigger. This
coarse strategy is appropriate to the initial single restaurant, with a deliberate
throughput tradeoff. It does not promise coordination with unsupported direct SQL
stock writes. Plan 03 identity lifecycle locks remain independent.

Application services own the outer transaction; internal collaborators never
commit. Nesting public entry points or wrapping them in a caller transaction is
rejected. Lock waits are bounded at five seconds, SQL statements at fifteen.
Transient database conflicts roll back and return `RetryableConflict`; retry the
whole operation. No external calls occur under business locks.

The entity manager is cleared on entry and after rollback. Caller entities supply
identity only; unflushed edits are discarded. Returned entities are read results,
and subsequent use cases accept their IDs. Reload after a failed operation. The
existing entities' public properties are not a supported mutation API.

## Authorization and future HTTP error mapping

| Capability | Manager | Chef | Waiter |
| --- | --- | --- | --- |
| Catalog, recipes, prices, menus | yes | production recipe read | no |
| Suppliers, products, purchases, inventory | yes | no | no |
| Production, waste | yes | yes | no |
| Open/add/cancel orders, close customer bills | yes | no | yes |
| Preparation/ready, used-input cancellation decision | yes | yes | no |
| Serve | yes | no | yes |
| Customer-facing closed bill | yes | no | yes |
| Sold costs and margins | yes | no | no |

Inactive or missing actors are denied, including stale authenticated objects.
Chef and waiter privileges do not inherit from one another.

| Error | Suggested future response |
| --- | --- |
| Symfony `AccessDeniedException` | 403 (anonymous authentication handled by firewall) |
| `RecordNotFound` | 404 |
| `InvalidArgumentException`, `OverflowException` | 422, validated input error |
| `BusinessRuleViolation` | 409, explain the failed business rule |
| `RetryableConflict` | 409, refresh and retry the entire operation |

Programming errors and unexpected infrastructure exceptions must not be exposed
as raw exception messages. Service messages are internal; future adapters provide
French user-facing translations.

## Implemented contracts

- `Decimal`: exact arithmetic, schema-aware storage, positive/nonnegative
  quantities, nonnegative costs and MAD money. Rounding is half-up (ties away from
  zero); fractional pieces to .001 are supported.
- `UnitConverter::convert()` preserves conversion precision. `toCanonical()`
  applies the ingredient dimension and storage validation.
- `RecipeService`: create ingredients/dishes, update metadata, replace direct
  recipes, activate/deactivate dishes, upsert category pricing rules and read
  chef-facing production recipes. Ingredient type/unit cannot be remapped.
- `MenuService::create/update/setActive()`: reconcile menu options, validate
  supported categories, require all three categories before activation. Static
  `validateSelection()` enforces one distinct member per category; order stock
  checks belong to OrderService.
- `StockService` is internal: increase/decrease, aggregate reserve/release and
  consume only inside an authorized BusinessTransaction. Source IDs must already
  be persisted. Purchase receipts use invoice value; production uses batch cost;
  adjustments use current known valuation. Direct stock-field editing is not an
  application operation. A movement cannot be updated or deleted through Doctrine.
- `PurchasingCatalogService::saveSupplier/saveProduct()` validates local supplier
  data and RAW package dimensions. A referenced product cannot change ingredient;
  optional API metadata is preserved. Product deactivation is unsupported by the
  agreed model; supplier and ingredient deactivation remain available.
- `PurchaseService::create/replaceLines/order/receive/cancel/total()` uses existing
  DRAFT/ORDERED/RECEIVED/CANCELLED statuses. Ordering fixes package snapshots;
  receiving uses the entire purchase once. Received purchases and lines are
  immutable. `AlreadyReceived` is an explicit conflict, never a second receipt.
- `ProductionService::preview/confirm()` accepts planned canonical quantity and
  actual positive output at confirmation. Preview returns required/available
  direct stock without reservation. Confirmation returns a ProductionReceipt ID,
  quantities and timestamp; chef results exclude financial fields. Nested
  preparations consume their own physically stocked direct components.
- `WasteService::declare()` accepts ingredient ID, positive quantity, input unit
  and reason, returning a movement ID. It cannot deduct reserved stock.

Production has no client idempotency key in the agreed model. Each new confirmation
records a distinct physical batch, even with identical quantities. Existing batch
IDs cannot be re-applied or appended to. Preview does not guarantee later stock;
record completed production promptly and revalidate at confirmation. Zero-output
failures use declared input waste rather than a zero-yield batch. Normal yield loss
is already valued in actual output and is never deducted again as separate waste.

- `InventoryService::create/count/preview/refresh/validate()` manages manager-only
  physical snapshots for both RAW and PREPARED stock, including inactive stock.
  NULL counts must be completed; zero is valid. Refresh replaces a draft snapshot
  and its timestamp, resets every count, and requires a full recount. Validation
  rejects intervening/same-second movements, physical divergence and counts below
  reservations; each nonzero discrepancy posts one linked adjustment.

Inventory timestamps have second precision. A same-second movement is deliberately
treated as ambiguous even if it occurred just before capture; refresh and recount
are required. No quantity-only shortcut permits net-zero intervening movements.
Validated inventories/counts are immutable and replay creates no adjustment.

- `PricingService::estimate/suggest()` exposes current financial estimates only
  to managers. FoodCostEstimate.exactCost is NULL when unknown, with unresolved
  ingredient IDs. Dish.cost is a nonnullable diagnostic cache and must never be
  displayed as a known current estimate without this typed result.
- `applyAutomatic/applyCategory()` explicitly approves formula prices for
  AUTOMATIC dishes only. `setManualPrice()` switches to MANUAL; `setMode()` changes
  eligibility without changing price. `refreshAllCosts()` reconciles fixture costs.
  Purchases, production, recipes and pricing-rule edits never silently reprice.

Suggested price uses the exact direct cost sum, not the rounded Dish.cost cache.
Stocked preparations retain their actual weighted cost when raw prices change.
Current estimates remain separate from order/consumption snapshots. Food margin
is gross food margin, not net restaurant profit; zero selling price has no margin
percentage. Theoretical never-produced preparation estimates are not substituted
for physical stock valuation.

- `OrderService::open/addDish/addMenu/close/cancel()` is manager/waiter-only.
  DRAFT/CONFIRMED are open sessions. Additions confirm and reserve immediately;
  quantities cannot be edited. `addMenu()` returns separate groups (three children
  each), with a per-operation maximum of 1000 groups to bound work.
- `OrderItemWorkflow::start/ready()` is chef/manager-only; `serve()` is
  waiter/manager-only. The chain is PENDING → PREPARING → READY → SERVED, with no
  skipping or terminal replay. Stock stays reserved until serving/cancellation.
- `cancelItem()` accepts NULL usage decision for a pending waiter/manager
  cancellation. Preparing/ready needs an explicit boolean from a chef/manager;
  used inputs also require a waste reason. `cancelMenu()` applies this to the
  whole group with decisions keyed by prepared child IDs. Any served child blocks
  group cancellation. Individual menu-child cancellation is forbidden.
- Close only after all items are served/cancelled and a commercial sale exists.
  An empty/all-cancelled order uses `cancel()` after all item/group cancellations.
  Closure checks ownership, not globally zero reservations shared by other orders.

Order/item/menu mutation results are immutable operational DTOs without costs or
entity references. Confirmed quantities, prices and ingredient snapshots cannot
be rewritten; cancel and re-add instead. Served/cancelled items and closed orders
are immutable through Doctrine, including late consumption and lazy child paths.
The model supports full reserved-input waste only. Partial usage, exceptional
menu replacement and partial refunds after a served child are deferred.

- `BillCalculator::customer()` permits waiter/manager access to a finalized
  CustomerBill: reference, table, timestamps, commercial items and revenue. Menu
  selections show snapshot dish names; allocated child prices are not extra sales.
- `BillCalculator::financial()` is manager-only and returns FinancialBill with
  the customer bill, exact sold food cost, final MAD cost, gross food margin and
  nullable margin percentage. Open/cancelled orders have no finalized bill API.

Revenue uses served standalone snapshots plus each fulfilled menu once. Sold food
cost uses serving movements only; cancellation/end-service waste is separate.
Exact consumption sums are retained, final cost rounds once to MAD cents, and
gross margin subtracts that final cost. Negative margins are valid; zero revenue
has no defined percentage. These totals do not represent net restaurant profit.
Historical table numbers cannot be renumbered after a finalized bill references
them; deactivation remains possible. No invoice/payment/tax entity was added.

Future reporting filters `closedAt` by an Africa/Casablanca local business date
converted to a UTC half-open [local midnight, next local midnight) interval. Both
boundaries must be converted independently because offsets can change. Waste is
reported separately by movement date. Reporting queries and interfaces are deferred.

Positive incoming/weighted stock value that rounds to zero at eight-decimal
unit-cost precision is rejected for manager resolution. It is never interpreted
as free stock. Real zero-value receipts are supported and carry ledger evidence.

Reservation collaborators require all ingredient requirements of each affected
item, including all newly created menu children in a single reserve call. The
stored reserved balance must reconcile with active requirements. After release
or consumption the orchestrator immediately flushes terminal item status before
another sibling operation. Serving consumes the direct stocked preparation; its
raw components are never consumed a second time.

No destructive catalog deletion is exposed. Deactivation preserves history.
Inactive ingredients cannot be newly referenced, purchased or produced; usable
existing stock and existing recipe references remain consumable. Ingredient
deactivation does not rewrite trigger semantics or dish manager activation.
