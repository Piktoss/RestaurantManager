# Persistence and fixture decisions

The Mermaid diagram defines 22 domain tables. The Auth module owns users and invitations. Its `app_user` table avoids the PostgreSQL keyword `USER`. Symfony Messenger manages its own transport table.

## Stored values

- Store ingredient and package quantities as `numeric(20,3)` and dish counts as integers. Ingredients use grams, millilitres or pieces. Selling and purchase prices have two fractional digits, costs have eight, and target margins have four. PHP represents decimals as strings and times as `DateTimeImmutable`. PostgreSQL stores the corresponding UTC instants using `timestamptz`.
- `User::$passwordHash` maps to the diagram's `password` column. Callers supply a password hash or invitation token digest before persistence. Normalize email spelling consistently before writing or looking up an account.
- Keep order and purchase snapshots independent of current catalog values. Each purchase contains one line per product. An order can contain repeated dishes or multiple occurrences of the same composed menu.
- Optional contact details, descriptions, images, API metadata, lifecycle timestamps and movement sources can be null. An unknown allergen record defaults to `UNKNOWN` in PHP and may have null lists. A counted inventory line carries a physical count, including zero.

## Vocabulary to confirm

The diagram leaves categories and most workflow values open. Categories remain strings shared by dishes and pricing rules. The following values are accepted by both PHP and PostgreSQL.

| Field | Values |
| --- | --- |
| User and invitation role | MANAGER, CHEF, WAITER |
| Pricing mode | AUTOMATIC, MANUAL |
| Order status | DRAFT, CONFIRMED, CLOSED, CANCELLED |
| Item status | PENDING, PREPARING, READY, SERVED, CANCELLED |
| Purchase status | DRAFT, ORDERED, RECEIVED, CANCELLED |
| Inventory status | DRAFT, VALIDATED |
| Allergen status | UNKNOWN, KNOWN |
| Movement type | PURCHASE, PRODUCTION_INPUT, PRODUCTION_OUTPUT, SERVING, WASTE, INVENTORY_ADJUSTMENT |

The diagram allows each movement source to be null independently. It leaves source exclusivity and source requirements by movement type unspecified. Confirm those rules before implementing movement workflows. Changes to enum values require a coordinated PHP change and a new migration.

## Invariants for later services

- Validate actor roles and invitation eligibility, match acceptance to the invited email and role, and consume the token atomically.
- Require prepared parents for component recipes and reject indirect cycles. Enforce actual component use and yield when recording production.
- Validate minimum child counts when completing an aggregate, including purchase lines, menu selections, order ingredient snapshots and production movements. Check that selected dishes belong to the purchased menu and its order.
- Lock ingredient rows in a consistent order, revalidate stock and reserve, release or consume quantities in a single transaction. Link movements to their actual ingredients and sources, and prevent repeated consumption or receipt.
- Enforce permitted status transitions, bill immutability and menu pricing in services. Database foreign keys restrict deletion of referenced records.

Database triggers calculate availability for one portion using only direct recipe lines. After writing stock or a recipe through Doctrine, refresh an already-loaded dish before reading its derived flag.

## Plan 02 demonstration fixtures

- Fixtures live in their feature modules and are discovered only in development
  and test environments. Doctrine FixturesBundle and BCMath are development
  requirements. `FixtureDecimal` is a fixture-only utility; it does not implement
  a purchasing, production or pricing service.
- Categories remain `STARTER`, `MAIN_COURSE` and `DESSERT` strings. Existing roles
  are `MANAGER`, `CHEF` and `WAITER`, rather than the future Symfony `ROLE_*`
  vocabulary. Existing signed production movements are `PRODUCTION_INPUT`
  (negative components) and `PRODUCTION_OUTPUT` (positive prepared output).
- The persistence-only `User` does not implement Symfony's password interface.
  The user explicitly approved a fixture-only adapter implementing
  `PasswordAuthenticatedUserInterface`, used with `UserPasswordHasherInterface`.
  It reads the stored hash from the existing entity. No authentication flow or
  security configuration was added.
- All stock starts at zero. Received purchase lines create one movement each;
  ordered purchases create none. Fixtures update balances exactly once because
  the existing triggers only maintain dish availability.
- Incoming raw quantities use purchase package snapshots. Weighted-average cost
  uses invoice value and current stock value. Production consumes only direct
  components, including prepared bouillon, and values actual measured yield.
  Prepared stock uses the same weighted-average rule. Waste preserves unit cost.
- Decimal strings and BCMath use intermediate scale 20 and half-up rounding:
  quantities to 3 places, unit and dish costs to 8, selling prices to 2. Automatic
  prices use `cost / (1 - targetMargin / 100)`; manual prices remain explicit.
- Dates are fixed UTC instants from 29 November through 2 December 2026. Product
  metadata remains manually entered and allergens explicitly unknown. Fixture
  generation performs no external API requests.
- Acceptance tests use opt-in disposable PostgreSQL databases and transaction
  rollback. Reproducibility compares every domain column across all 22 tables,
  replacing generated keys with related-row fingerprints and excluding password
  hashes. See [the fixture report](../FIXTURES.md) for counts and results.

## Plan 04 exact arithmetic

- BCMath is a production requirement. Shared `Decimal` uses decimal strings,
  exact addition/subtraction/multiplication and 48 guard digits for division.
  Half-up (ties away from zero) rounding occurs at storage boundaries: quantities
  3 digits, costs 8 digits, MAD 2 digits. Overflow and positive quantities rounding
  to zero are rejected. Unit conversion preserves precision before storage.
- Fractional pieces are permitted to .001, consistently with the existing
  numeric(20,3) model. The canonical Unit enum remains g/ml/piece; kg/l are input
  and display units only. Cross-dimension conversions require an explicit rule
  and are currently rejected.
- The user approved nullable inventory counted quantities for 04.6: NULL means
  uncounted and zero is an actual count. Only a new forward migration is allowed.

## Plan 04 catalog and transaction policy

- Business entry points use one READ COMMITTED transaction and advisory lock
  (33705,1), followed by fresh actor/aggregate/ingredient locks. Ingredient sets
  are sorted. This serializes graph edits and availability-trigger writers at
  the initial restaurant scale. Five-second lock conflicts return a controlled
  retryable error after complete rollback; no partial retry or network I/O.
- Mutation APIs accept trusted actors and reload persisted permissions. Caller
  entities supply identity only; unflushed edits are discarded on entry. Direct
  entity field changes are not an application API. Internal stock collaborators
  must participate in an authorized outer operation.
- Manager activation is separate from stock availability. Inactive ingredients
  cannot be newly referenced, purchased or produced, while existing usable stock
  and recipe references remain consumable. No type/unit remapping or destructive
  catalog deletion is exposed. Recipe/menu edits preserve historical snapshots.

- Received purchases and their line snapshots are immutable through services and
  Doctrine guards. Package snapshots are finalized at ordering; receipt is whole,
  atomic and replay-protected. Repeated ingredient brands are valued in stable
  purchase-line ID order with schema rounding after each receipt.
- Positive value becoming zero at eight-decimal unit-cost precision is rejected,
  including weighted-average dilution. Zero-value receipts remain known-free via
  incoming ledger evidence. This explicit precision limit requires resolution,
  never silent free-food valuation or an unapproved schema expansion.

- Preparations remain physically stocked. Production scales planned direct
  components, sums exact input cost products, stores batch cost once at scale 8,
  and values actual output using that total. It never recursively consumes raw
  components of an existing prepared input. Normal yield loss creates no second
  stock deduction. Positive-to-zero batch valuation is rejected explicitly.
- Preview reserves nothing. Physical batch confirmation is atomic; committed
  batches and their movements are immutable. The model lacks a client submission
  idempotency key, so identical new confirmations are distinct batches; no time or
  quantity heuristic suppresses legitimate production.
- Kitchen waste is an unreserved negative movement with actor, reason and current
  cost. Prepared waste deducts prepared stock only. Reserved loss is handled by
  controlled order cancellation. Waste is separate from sold-food cost.

- The approved inventory forward migration stores uncounted values as NULL.
  Draft refresh replaces expected stock and snapshot instant (`createdAt`) and
  resets every count; validated snapshots/counts remain immutable. Physical
  movement at or after the snapshot requires recount, including net-zero changes.
  Existing timestamp precision is one second, so equal-second movements are
  conservatively rejected. Counts below reservations require their resolution
  before inventory validation. Zero discrepancies post no movement; adjustments
  retain known current valuation, with no fabricated incoming purchase cost.

- Current food estimates use direct physical ingredient unit costs and exact
  products through scale 11. Persisted Dish.cost rounds once to scale 8, while
  pricing suggestions use the exact sum and round only final MAD. Known-free
  requires incoming valuation evidence; never-valued zero remains explicitly
  unknown. The nonnullable Dish.cost cache is diagnostic when unknown; future
  interfaces must use FoodCostEstimate rather than infer availability from zero.
- Recipe, purchase and production use synchronous costing coordination in the
  same transaction. Raw changes do not theoretically revalue already stocked
  preparations. Automatic mode is manager-approved formula eligibility, not
  uncontrolled repricing; manual and approved prices stay unchanged until an
  explicit manager action. Historical order cost/price snapshots never refresh.

- Existing DRAFT/CONFIRMED order states represent an open table session; newly
  opened orders are CONFIRMED. Lock table before checking its active session.
  PENDING items are confirmed, reserved kitchen work, not a shopping cart. Each
  purchased menu creates three one-portion children with largest-remainder cent
  allocations; only the menu's fixed snapshot is commercial revenue.
- Serving consumes direct snapshot quantities at current locked actual valuation,
  releases reservations and records immutable movement costs. Rounded per-portion
  OrderItem.unitCost is not the authoritative full bill cost. Pending cancellation
  releases; prepared/ready requires a trusted kitchen use decision and full-input
  WASTE when used. Entire menu cancellation is required before any child is served.
- Closed bills require all items terminal, fulfilled/cancelled whole menu groups,
  complete serving ledger and ownership reconciliation. Other orders may retain
  reservations on shared ingredients. All-cancelled/empty orders are cancelled,
  not closed as financial bills. Operational results omit cost/margin fields.

- Finalized bills are immutable typed projections of closed order snapshots and
  actual SERVING movement costs. Commercial revenue counts each fixed-price menu
  once. Waste is excluded from sold food cost. Exact consumption totals are kept;
  final MAD cost rounds once, margin subtracts that final cost, and zero revenue
  has no margin percentage. Gross food margin is not net restaurant profit.
- Closed bill table labels are preserved by rejecting renumbering/deletion of a
  table referenced by closed orders. No table-number snapshot column was added.
  Customer bills expose no cost data; manager-only financial projections are
  separate. Computed totals may exceed unit-price storage precision because no
  bill-total column exists; all computed amounts retain exact decimal strings.
- Future business-date reporting uses closedAt with independently converted
  Africa/Casablanca local midnights and UTC half-open intervals. Waste is separate
  by movement date. Report queries, application interfaces, OFF integration and
  Plan 05 remain outside this implementation.
