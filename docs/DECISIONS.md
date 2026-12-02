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
