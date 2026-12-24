# SmartERP — Project Memory

## Overview
Manufacturing/trading ERP built on Laravel 10 + Blade for a single company. Handles the full business cycle: orders → production (PTC) → delivery/packing → procurement → inventory → finance → payroll/HR.

---

## Tech Stack
- **Backend:** Laravel 10.10, PHP 8.1+, MySQL (`smarterp_erp` DB per .env, localhost; an older `smarterp` DB also exists)
- **Auth:** Session-based; Sanctum for API; full RBAC via Role/Permission models + Policies
- **Frontend:** Blade + jQuery/vanilla JS; Bootstrap, DataTables, ApexCharts, Summernote (AmCharts / CKEditor bundles were never loaded; removed 2026-11-26)
- **Build:** Vite 5 (laravel-vite-plugin), Axios
- **Packages:** spatie/laravel-activitylog, guzzlehttp/guzzle
- **Drivers:** Session=DB, Cache=file (config/cache.php reads `CACHE_DRIVER`, default file; a `CACHE_STORE` key in .env is a Laravel 11 name and is not read), Queue=DB, Mail=Log, Broadcast=Log
- **Dev URL:** http://05_smarterp.test (XAMPP)

---

## Folder Structure
```
app/
  Console/             Artisan commands
  Exceptions/          Custom exception handler
  Helpers/             NumberHelper.php (currency/number formatting)
  Http/
    Controllers/       48 controllers (thin — delegate to repositories)   [counts 2026-11-25]
    Middleware/        is_admin, all, auth, guest + framework middleware
    Requests/          44 FormRequest classes (validation + authorization)
    View/Composers/    PrintComposer.php
  Models/              55 Eloquent models
  Policies/            24 Gate policies
  Providers/           RouteServiceProvider, EventServiceProvider, etc.
  Repositories/        49 classes, 46 implementing GlobalInterface
  Support/             DocumentNumbers, Uploads, UniqueIndexGuard, DeletionImpact, ...
database/migrations/   73 migration files; database/schema/mysql-schema.sql = core table structure
resources/views/       246 Blade files
  index.blade.php      Main layout (header, sidebar, footer); assets come from public/assets/
  print/               Self-contained print templates
  reports/             Report-specific views
routes/
  web.php              ~435 routes grouped by module
  api.php              Minimal — Sanctum auth only
```

---

## RBAC & Auth System

### User Roles
- Roles are data (`roles` table, Settings > Roles); what a role may do comes only from its permissions.
- The only role constant is `User::ROLE_ADMIN = 1` (full access via `Gate::before`). `ROLE_MANAGER` / `ROLE_ACCOUNTANT` were removed 2026-11-26 (unused, and id 2 is not Manager).
- Roles in the test copy of the data (2026-11-26): 1 Admin, 2 Store Incharge, 3 Accountant, 4 Export, 5 Director, 6 Manager.

### Permission Flow
1. `permissions` table stores named permissions
2. `permission_role` pivot links permissions to roles
3. `User::hasPermission(string $name): bool` — queries `permissions` joined with `permission_role` via user's `role_id`
4. `User::isAdmin(): bool` — checks `role_id === 1`

### Middleware Aliases (Kernel.php)
| Alias | Class | Guards |
|---|---|---|
| `is_admin` | Admin | Requires `role_id == 1`; else redirect to login |
| `super_admin` | Main admin account | `User::isSuperAdmin()`: Admin role AND id = `config('app.super_admin_user_id')` (env SUPER_ADMIN_USER_ID, default 1); else 403. Reset Test Data only |
| `all` | All | Requires `role_id == 1` OR any role assigned; else redirect to login |
| `auth` | Authenticate | Standard Laravel auth; redirects unauthenticated to login |
| `guest` | RedirectIfAuthenticated | Redirects authenticated users to home |

### Route Protection Pattern
- Admin-only routes: `middleware('is_admin')`
- All authenticated users: `middleware('all')`
- Policies handle per-resource authorization inside controllers via `$this->authorize()`

---

## Core Modules
| Module | Controllers | Notes |
|---|---|---|
| Auth/Admin | AuthController, AdminController | Login, user & role management |
| Orders | OrderController | Order no `SLE-O001-25`, job no `{customer_no}/J{YY}-{NNN}`, stage tracking |
| Delivery | DeliveryController, PackingListController | Packing cartons, commercial invoices |
| Purchase | PurchaseController, ReceiveController, ReturnController | POs, receiving, returns |
| Inventory/Stock | StockController | Daily issuance, PTC, wages ledger |
| Products | ProductController, ProductCostController, ProductMaterialController | BOM-style materials |
| Finance | TransactionController, BankController, AssetController, LiabilityController | Multi-currency, dual ledger, asset / liability registers |
| HR | AttendanceController, PayrollController | External MDB DB for attendance data |
| Config | CategoryController, HeadController, CompanyController (roles: AdminController) | Lookup tables |
| Reports | ReportController | Stock requirements, ledger analysis |

---

## Key Models (by domain)
- **Auth:** `User` (role_id FK), `Role`, `Permission`, `PermissionRole`
- **Parties:** `Customer`, `Vendor`, `Employee`, `Company`
- **Catalog:** `Product`, `ProductMaterial`, `ProductCost`, `ProductType`, `Material`, `Machine`, `Category`, `Head`, `HeadType`
- **Sales:** `Order`, `OrderItem`, `Delivery`, `DeliveryReturn`, `DeliveryReturnItem`
- **Packing:** `PackingList`, `PackingCarton`, `PackingCartonItem`
- **Procurement:** `Purchase`, `PurchaseItem`, `Receive`, `ReceiveMaterial`, `Returns`, `ReturnMaterial`
- **Inventory:** `Stock`, `StockItem`, `IGroup`, `IGroupItem`, `MProcess`
- **Finance:** `Transaction`, `Bank`, `Asset`, `Liability` (same `assets` table, `kind` column)
- **HR:** `Salary`, `Attendance` = policy target only (`Attendance::class` => AttendancePolicy; the file app/Models/Attendance.php declares `AttendanceModule`, so the name never loads a class; works because the policy map is keyed by the string) (WorkTime removed 2026-11-21, table kept unused; `WorkHoliday` restored 2026-12-07 as Work Holidays, see Payroll)
- **System:** `Image`, `Settings` (dummy — policy binding only, no DB table)

### Model Notes
- **No Eloquent relationship methods are defined on models** — joins and related data are handled inside repository query methods via raw joins or separate queries. Do not expect `$order->items` to work; use the repository instead.
- **IGroup** (table: `igroups`, PK: `igroup_id`) — Issuance Group; groups stock issuances linked to an order. Fields: `igroup_no`, `order_id`, `igroup_date`, `igroup_status`, `description`.
- **MProcess** (table: `mprocess`, PK: `mprocess_id`) — Material Processing record; tracks PTC-related material movement between purchase items and stock items. Fields: `purchase_id`, `purchase_item_id`, `stock_item_id`, `before_mid`, `before_qty`.
- **Settings** — No DB table. Exists solely as a target for `SettingsPolicy` binding.

---

## GlobalInterface Contract
The repositories (46 of the 49 classes in `app/Repositories/`) implement this interface (`app/Repositories/GlobalInterface.php`):
```php
public function all();
public function get($id);
public function store(array $data);
public function update($id, array $data);
public function delete($id);
```
Additional domain-specific methods are added per repository beyond these five.

---

## Key Business Logic

### Order Flow
- Order created → `job_no` = `{customer_no}/J{YY}-{NNN}` (`OrderController::generateJobNumber()`); `order_no` is typed by the user, `SLE-O{NNN}-{YY}` (`Order::generateOrderNo()`) only when left empty. Both via `App\Support\DocumentNumbers` (see "Stabilisation 2026-11-25")
- Order has stages tracked via PTC (Process Travel Card)

### PTC (Process Travel Card) Flow
- Manufacturing tracking system; stock records carry `ptc_id`, `current_stage_id`, `next_stage_id`, `is_ptc_master`
- The PTC master row is itself the initial issuance (I001); later issuances have `ptc_id` = master, `stock_type` 2; receipts have `ptc_id` + `issue_id` = the issuance they are received against (always required)
- PTC master status: 6 In Progress, 7 Completed, 9 Closed Early. "Finished" checks must use `!= STATUS_PTC_IN_PROGRESS`
- `stocks.end_stage_id` = planned last stage (NULL on old PTCs -> product's last stage). One finish action (`ptc.close` -> `PtcStockRepository::finish()`) stores Completed if the end stage is fully received, or (2026-12-14) if the PTC was moved to its end stage with Move to Next Stage after some output was received; else Closed Early. At the end stage with stages without recorded work (`stageSummary()['unworked']`) the user may still choose Close Early (`early`). Never finished automatically
- All PTC stock logic lives in `PtcStockRepository` (locks the master row, validates, throws `PtcStockException`)
- **Stage workflow (user-confirmed 2026-10-12): the PTC start stage is the stock it starts from (e.g. Stage 1 = unfinished product bought in), NOT a work stage. Each issuance moves product from stage X to its Issue For stage Y, and it is received into Y.** Stage 1 -> 2, receive in 2; issue 2 -> 3, receive in 3; PTC 1..3 complete
- `stocks.start_from` (master, 2026-11-12): `stock` (default; NULL on older PTCs = same) = the start stage is stock already held, first issuance for the stage after it; `materials` = started from raw materials, the start stage IS the first work stage (master issue_for/current = start stage, received there, no "Starting stock" stage status, first movement shown as "Raw Materials"). One rule: `PtcStockRepository::firstWorkIndex()` (used by ptcStore, issueStages, stageSummary); `Stock::startsFromMaterials()`. Chosen on the Create PTC form ("Start From")
- `stocks.start_stage_id` (master) stores the start stage; the master's `issue_for` = the stage after it (= `current_stage_id` at creation). Legacy masters (start_stage_id NULL) stored the start stage as `issue_for`; `startStageId()` falls back to that. `php artisan ptc:backfill-start-stage [--dry-run]` corrects them (stage labels only, no stock change) - user had NOT run it as of 2026-10-12
- Stage Progress: start stage shows status `start` ("Starting stock") when no work was issued for it
- Stage display: `stocks.current_stage_id` on issuances/receipts/releases is NOT the movement stage. Show movements via `PtcStockRepository::movementStages()` + `ptcStageMove` partial: issuance = product line stage(s) -> `issue_for`; receipt = its issuance's from-stage(s) -> received item stage(s); release = item stage -> General Stock
- `nextStageId()` (stage after a given stage, capped at the end stage) is the default Issue For of a new issuance (after the current stage, or after the PTC-stock stage being transferred)
- Issue For must be one of the PTC's work stages (`issueStages()`: stage after start .. end). Issuing for a later stage advances the master's `current_stage_id`/`next_stage_id` (never backwards)
- Receive Into defaults to the issuance's `issue_for` and lists it + Rejected; a "Show all" checkbox lists every product stage for manual flows. Server accepts any of the product's stages or Rejected
- Display references come from `PtcStockRepository::references()` (I001 = master, R{n}-I{seq}, REL{n}); stored `stock_no` numbers skip the master, so never display them directly

### PTC Virtual Stock (exists only inside /ptc)
- `stock_items.ptc_virtual = 1` marks movements internal to a PTC; **every general product-stock query in `StockItemRepository` filters `ptc_virtual = 0`**
- Product received on a PTC receipt -> `ptc_virtual = 1` (PTC stock, not general stock). Materials/components returned -> `ptc_virtual = 0` (back to general stock)
- Transfer to another stage = PTC issuance line with `ptc_virtual = 1` (source "This PTC's Stock")
- Release to general stock = `stocks` row `stock_type` 1, `stock_status` 8 (`STATUS_PTC_RELEASED`), `table_name` `ptc_release`, `ptc_id` = master; its items are ordinary `ptc_virtual = 0` stock-in
- available(product, stage) = received - transferred - released
- Products on an issuance must be received back in full (outstanding = issued - received, any stage incl. Rejected 105); materials may vary; components capped at issued
- Close is blocked while product is outstanding or PTC stock remains; closing changes only the status (stages keep their actual status, no stock movement)
- Component returns (2026-11-12): on the PTC receive form each returned component is Unused (back to general stock at the stage it was issued from) or Damaged (posted r_stage_id = 105 -> component's Rejected stage, outside usable stock). No new column: damaged = received component lines at stage 105. issuanceBalances components carry issued / received / unused / damaged / returnable; consumption components carry unused / damaged; unused + damaged together capped at issued
- "No component" must be stored as NULL, never 0 (general stock uses `component_product_type_id IS NULL` for product lines)
- Component lines (another product used to make the PTC product) are recorded at the COMPONENT's own stage(s), never the PTC product's stage: `StockBatchRepository::componentStageSplit()` splits the quantity over the component's stages holding stock the order may use (own + free batches, rejected excluded, component's final stage first). PTC create/edit/issue all use it; forms show `componentStock()->sum()` (2026-11-11)
- PTC page lists issuances newest first by sequence (stock_id desc), not by date
- Gate pass print (2026-11-11): `ptc.movement.print` (`/ptc/{id}/movement/{movementId}/print`, `print/ptc-movement.blade.php`) prints one issuance (Outward), receipt (Inward) or release (Release Note) with signature lines; linked from the View/Items modal footer and each receipt card in the Receivings modal. Data via `PtcStockRepository::movementRecord()` / `movementItems()` (resolves work_logs ids to names)

### PTC Re-Work (2026-12-14)
- Rejected pieces held by a PTC can be issued again ("Send for Re-Work" on the Rejected row of PTC Stock = the issue form with Rejected as Product Stage); Issue For defaults to the stage they were rejected at (`nextStageId()`), any earlier work stage may be picked. No column stores re-work: it is derived
- `PtcStockRepository::pieceFlow()` + `App\Support\PtcPieceFlow` replay the PTC's documents in stock_id order: a piece is re-worked at a stage when it is issued for a stage it was already issued for, so a piece sent from Stage 3 back to 2 counts as Re-Work at 2 and again at 3 (user-approved). Mixed stock: the pieces that repeat the stage are taken first
- Printed card (`stageCard`): QTY = first-time pieces, Re-Work = repeated pieces, Rej = every rejection, Pass QTY = pieces that passed, each once. Stage Progress on the PTC page still shows the gross issued / received

### General Issuance (2026-12-15, owner request)
- Production > General Issuance (`/general-issuance`, `GeneralIssuanceController` / `GeneralIssuanceRepository`): material handed out for any purpose, kept apart from PTC; no product, no stage, no machine, no wages. Worker (employee or contractor, `table_name` employee|vendor, '' + employee_id 0 when nobody) and order are optional; any material may be issued
- Issue = `stocks` stock_type 2, status 12, `GI-{YYMM}{NNN}`; return ("Receive Back") = stock_type 1, status 12, `issue_id` = issuance, `GR-{YYMM}{NNN}`, at most what is still out per material. Not returned = used. Lines are plain material `stock_items` (product_type_id 0), so the shared material stock formula, the material ledger and D3 cover them
- Edit: a material already returned cannot be removed or lowered below what came back (D4). Delete: blocked while returns exist; a return cannot be deleted once its material was used again (`stockInRemovalShortfalls`)
- Kept out of the old /issue paths: `StockRepository::receiveIssue()` and `documentKind()` skip status 12; Activity Log links go to `generalIssuance.show`. Permissions: own module `general_issuances_*` (GeneralIssuance model + GeneralIssuancePolicy, since 2026-12-15)

### Batch-Tracked Product Stock (2026-10-14)
- `stock_batches`: one lot of one product type. `source_type` is one of ptc | purchase | issuance | opening | split | legacy, with `source_id`. `order_id` = reserved for that order; NULL = free.
- Batch numbers:
  - PTC → `PTC-{no}`
  - purchase → `{purchase_no}` (one batch per purchase item)
  - issuance → the issuance `stock_no`
  - opening → `OPEN-{product_type_id}`
  - a `-2`, `-3` suffix is added when a document makes several batches
- `stock_item_batches` (stock_item_id, batch_id, quantity) records which batches a product line moved. A stock-out may draw from several batches; `SUM` per line = `stock_items.quantity`. Lines are never split, so every product line stays one row.
- Purchase receipts: `receive_materials.batch_id` is set in `ReceiveMaterialRepository`; returns reduce the batch through `receive_material_id`.
- A product line is `material_id = 0 OR component_product_type_id IS NOT NULL`, the same definition `pStock()` uses (`StockBatchRepository::whereProductLine`). Components count under the component product type.
- **Stock-ins get their batch automatically** through `StockItemObserver` → `StockBatchRepository::syncLine()` / `stockInAllocation()`:
  - PTC receipt or release → the PTC batch
  - normal issuance receipt → the issuance batch
  - opening stock (stock_id 1) → OPEN
  - delivery return → the batches the delivered line came from
  - anything else → its own batch

  PTC stage transfers (`ptc_virtual = 1`) → the PTC batch.
- Batch order follows its source: `StockObserver` handles issuance and PTC order edits; `PurchaseRepository::update` handles the purchase order.
- **General stock-outs** are allocated after their lines are written with `StockBatchRepository::allocateStockOut($stockId, $orderIds, $pins)`, or `allocateRecord($stockId, $pins)` for records with a single order:
  - the order's own batches first, then free stock, FIFO; never another order's batch
  - the record's own lines are excluded, so create and edit behave the same
  - a shortfall throws `StockBatchException` and the whole save is rolled back. The PTC repository rethrows it as `PtcStockException`.
  - Callers: DeliveryController store/update, StockController store/gstore/update/ptcStore/ptcUpdate, PtcStockRepository issue/updateIssuance.
- Batch quantities: `batch_qty["{pt}_{stage}"][batch_id] = qty` (partial `batchPicker.blade.php` on delivery add/edit and, through `batchChoices.blade.php`, on PTC create/issue). Picked quantities are taken first, the rest on Auto; picks beyond the issued quantity or for a stage not issued throw. A plain batch id (old pin) still means "everything from that batch". `recordPicks($stockId)` pre-fills edit forms.
- Deliveries:
  - `stock_items.order_id` records the order each line was delivered for (`markLineOrders`; for multi-order deliveries, the order whose reserved batch the line took)
  - `orderDelivery($orderId, $excludeStockId, $orderIds)`: stockIn = allowed batch stock, stockOut = 0, plus `batches` for the picker
- /stock shows Free / Reserved per product and stage, plus a Batches table in the stage modal (`StockBatchRepository::stockByProduct()`).
- **Batches screen** (`StockBatchController`, routes `batch.index` / `batch.show` / `batch.reserve` / `batch.split` under /stock/batches, views `batches`, `batchInfo`):
  - list of batches; detail page with stage balances, "Made From" (batches the source PTC/issuance consumed), splits and full movement history
  - permissions: `StockBatchPolicy` reuses stocks_access/show for viewing, and stocks_edit for changing
- **Changing ownership:** reserve/reassign/free updates `stock_batches.order_id`. A split creates a child batch `{batch}-S{n}` (`source_type` split, `parent_batch_id`) plus a `stock_batch_transfers` row (from, to, stage, qty).
  - Transfers move ownership only; they never create stock rows, so pooled totals and issuance listings are untouched.
  - `balanceQuery()` unions them in. Both models log activity.
  - `stock:backfill-batches --fresh` must not be used after manual reservations or splits.
- **Order status "To Make"** = remaining − reserved at the line's stage − reserved at other stages − in the order's open PTCs (`StockBatchRepository::orderProgress`, `PtcStockRepository::orderWorkInProgress` / `workInProgress` = outstanding issued + PTC stock).
- `orderRemainingItems` counts delivered/returned per line order (`stock_items.order_id`, falling back to the header order). The Order Status page and the Production Order print (Ordered / Delivered net of returns / Remaining, 2026-12-20) both read it.
- **Requirements report** (`StockRequirementRepository`):
  - each confirmed order's shortfall after its own reserved stock and PTCs, minus free stock and PTCs without an order
  - PTCs count their actual pieces in production, not the planned `[QTY:n]`
  - orders count what is still to deliver
  - the ledger report uses the same figures
- **PTC create / issue forms:**
  - `pstock` is `allowedStock(order)` (own + free)
  - the forms include `batchChoices` (batch quantity boxes per stage); the PTC edit form too, with `allowedStock`/`batchChoices` excluding the PTC's own lines and `recordPicks` pre-filling
  - normal issuance forms stay on Auto
- Balances: `StockBatchRepository::balanceQuery()`. The sum over batches equals the pooled `pStock()` figures. `php artisan stock:backfill-batches --check` reports missing or stale allocations and any total mismatch.

### Rejection stage, returns from any stage, stock adjustments (2026-11-22)
- `stock_items.rejected_stage_id`: on Rejection lines (stage 105) the work stage the pieces were rejected at; NULL = not recorded. PTC receipts into Rejection (product or damaged component) take the issuance's Issue For stage; PTC releases of Rejection are split per rejected-at stage (`RejectionRepository::ptcBuckets` + `split`, recorded stages first). `php artisan stock:backfill-rejected-stage [--dry-run]` tags older PTC receipt lines (run on the local DB? NO as of 2026-11-22 - dry run only, 3 lines)
- `RejectionRepository`: buckets = balance per product size + rejected-at stage (general stock, ptc_virtual 0). Movements without a stage are settled against the recorded stages (lowest id first; a recorded stage short takes from "not recorded" first), so buckets always sum to the Rejection stage total. /stock stage modal shows "Rejection by Stage"
- Purchase returns: product lines have Return From (any product stage or Rejection + Rejected At, partial `returnFromStage`); stored on `return_materials.stage_id` / `rejected_stage_id` (NULL = purchased stage). The vendor is still credited qty x purchase price (unchanged ledger). Because every stock query deducts returns at the purchased stage, `ReturnRepository::syncStageCorrections` posts a hidden pair per such line: stocks `table_name` purchase_returns (`Stock::TABLE_PURCHASE_RETURN`, status 11, source_id = return_material_id): in at the purchased stage (batch = the receipt's batch, none if the receipt has none) + out of the real stage (`allocateStockOut`, purchase's order then free). Purged / rebuilt on edit (purge BEFORE the lines change) and delete. Rejection returns are capped by the rejected-at bucket
- Stock Adjustments (Production menu, `StockAdjustmentController`, `stock_adjustments_access/show/create/delete`, model `StockAdjustment extends Stock` = policy target + list scope): stocks `table_name` stock_adjustments, stock_type 1 increase / 2 decrease, status 10, `ADJ-yymmNNN`. Materials or products at any stage / Rejection + rejected-at. Increase = own batch; decrease = chosen order's reserved stock then free (batches), materials may not go below 0, Rejection capped per bucket. No edit (delete + re-enter); deleting an increase is blocked once its stock was used
- Both new tables are excluded from the receivings list and the stock document delete flow; product ledger / batch history label them
- NOTE 2026-11-22: on smarterp_erp `stock:backfill-batches --check` reports 24 product/stage totals where batches are 0 (older purchase receipts without batch_id). Decreases / returns from another stage / deliveries are refused for those (batch stock 0). Plain `stock:backfill-batches` does nothing once batches exist; only `--fresh` rebuilds (drops manual reservations / splits) - reported to the user, not fixed

### Opening stock (fixed 2026-12-04)
- All opening lines live on stocks row 1 (`StockItemRepository::OPENING_STOCK_ID`). Product: one line per size + stage (`material_id` 0); material: one line per material
- Saves go through `StockItemRepository::syncProductOpeningStock($productId, $request->openingStock())` / `setMaterialOpeningStock()`, inside the save's transaction: changed lines updated in place, rows gone from the form deleted (also on a size no longer ticked), older duplicate lines merged; lowering / removing below what was already used is refused (D3, `StockBatchException` -> `fails` flash) via `stockInRemovalShortfalls(..., $lineQuantities)`
- `ProductRequest` (store AND update) refuses a size + stage listed twice (they used to add up: "Stage 1 -> Stage 2" gave 200 at Stage 2), a size or stage not ticked, and half-filled rows; the add / edit forms also check duplicates on submit. `MaterialRequest` validates the opening `quantity` (Edit Material used a plain Request)
- Live data 2026-12-04: 2 opening lines sit on unticked sizes (stock_item 512 product 302, 557 product 304); their Edit Product page now refuses to save until the row is removed or the size re-ticked (owner to decide)

### Stock Status Constants (on `Stock` model)
```
STATUS_NOT_RECEIVED       = 0
STATUS_COMPLETELY_RECEIVED = 1
STATUS_PARTIALLY_RECEIVED  = 2
STATUS_DELIVERY            = 3
STATUS_MACHINE_MATERIAL    = 4
STATUS_MATERIAL_PROCESSING = 5
STATUS_PTC_IN_PROGRESS     = 6
STATUS_PTC_COMPLETED       = 7   (PTC completed: end stage fully received)
STATUS_PTC_RELEASED        = 8   (PTC stock released to general stock)
STATUS_PTC_CLOSED          = 9   (PTC closed early, before its end stage)
STATUS_ADJUSTMENT          = 10  (stock adjustment, table_name stock_adjustments)
STATUS_RETURN_STAGE        = 11  (purchase return stage-correction pair, table_name purchase_returns)
STATUS_GENERAL_ISSUANCE    = 12  (General Issuance: type 2 = issue GI-, type 1 = return GR- with issue_id)
```

### Purchase → Stock Flow
`Purchase` → `Receive` (ReceiveMaterial items) → **approved qty** (not ordered qty) added to stock → `Returns` / `ReturnMaterial` deduct from stock

### Sales → Delivery Flow
`Order` → `Delivery` (delivery_no: `SLE-D001-26` format) → `PackingList` → `PackingCarton` → `PackingCartonItem`

### Finance / Dual Ledger
- All money flows through `Transaction` model
- `transaction_to`: destination (bank/cash/vendor/customer/employee)
- `debit` / `credit`: double-entry amounts
- `cc_amount`, `fb_charges`, `db_charges`: multi-currency fields (foreign currency charges)
- `ledger_flag`: distinguishes ledger entry type
- `payee_id` + `payee_bank_id`: recipient; `bank_id`: source bank
- `transfer_pair_id`: links two transaction records for bank transfers

### Transaction display & loans (2026-11-14)
- "General Voucher" is shown as **Journal Voucher** everywhere; the stored value stays `generalVoucher` (routes/views keep their names). Show type / party values with `transactionLabel($value)` (helpers.php, uses `TransactionRepository::TYPE_LABELS`), never `ucfirst()`
- View buttons in Transactions / Cash Book / Bank Ledger come from the `transactionViewButton` partial (one transaction_to -> show-route map; `admin` = bank opening balance -> BRS page). BRS and Transfer view pages share `transactionVoucherInfo`
- Loans: `TransactionRepository::loanSummary($party, $id, $excludeId)` = Give Loan (advance, credit) minus Receive Loan (receiveAdvance, debit, payroll deductions included); employees split fixed (NULL = fixed) / temporary. `ajaxLoan` + `loanSummary` partial on the Pay Employee/Vendor/Contractor add/edit forms; Receive Loan is capped at the outstanding loan (`loanRepaymentError`)
- Receive Loan amount: employee form posts it as credit, vendor/contractor forms as debit - store()/update() take whichever is set (vendor/contractor repayments used to be saved as 0)
- Batch half-page prints: `print.layout-voucher` with `sheetOnly` renders one sheet; `print.voucher-batch` + `$sheets` prints many (payroll "Print All Payment Vouchers" / "Print All Salary Slips")

### Vendor Payments
Linked to a purchase (`order_id` = purchase_id), a General Payment (`order_id` = 0, chosen on the Pay Vendor form; changed 2026-11-14 at the user's request), or a **journal voucher** (2026-11-19: Payment For posts `jv:{id}` -> `voucher_id` = the JV, `order_id` 0). Same debit/credit handling in every case; `describe()` labels them "General Payment" / "Journal Voucher #id".
- Pay Vendor lists the vendor's credit vouchers (amount in `debit` = payable up) with unpaid = amount - SUM(credit of payments with that voucher_id) (`TransactionRepository::vendorVouchers`); `linkVoucherPayment()` refuses more than the unpaid amount and copies the JV's `expense_head_id` onto the payment. A JV with payments cannot be deleted.
- Dashboard (2026-11-24): cards link to Orders / PTCs / Expense / Product Stock. Order: Orders in Progress (ALL confirmed orders, `OrderRepository::inProgress()`, due date asc) -> Open Purchase Orders (`PurchaseRepository::openPurchases()`: non-mprocess purchases with balance > 0, received = receive qty - returned qty per line capped at ordered; Pending / Partially Received; required date asc) -> Running PTCs (latest 10) -> price changes. Both first tables: DataTables `.js-dashboard-table`, no paging, ColReorder (bundled cr-1.4.1), stateSave keeps only column order. Purchases have no closed status, so an old never-completed PO stays listed
- Expense reporting = Expense page (`expenseRows()`: expense + bankCharges + vendor/contractor payments with voucher_id AND expense_head_id, head joined by payee_id / expense_head_id) and the dashboard "Expense This Month" card.

### Finance corrections (2026-12-18)
- **Sides**: bank opening balance = `debit`; delivery expense = `credit` (older rows may be the wrong way round: `finance:fix-entry-sides` lists them with before / after balances and changes them only with `--apply`; owner approval needed first)
- `expenseTotal($from, $to)` = the Expense page total including delivery expenses and bank charges; the dashboard uses it
- Customer balance = `customerReceivable()`; delivery returns reduce it at the order price, freight is not refunded
- Voucher numbers: `voucherNo($id, $date)` (the transaction's own year), never `date('y')`
- Type `wages` means two things in the party ledgers: wages earned (built from a work receipt, `transaction_id` null, has `stock_id`) and wages paid (a transaction). Paid rows have View (Print is on that page); no Print buttons in the ledger rows (owner, 2026-12-18); check `transaction_id` first. Earned rows: Info popup, with Print inside it = `print/wages` (Wages Slip, `vendor.wages.print` / `employee.wages.print`), built from the ledger's own wage row

### Journal vouchers are non-cash (user decision 2026-11-19)
- An invoice is posted as a JV (vendor Credit Voucher): it changes only the party's payable, never cash / bank. Cash / bank move only when Pay Vendor pays it.
- Every cash / bank query in `TransactionRepository` filters `ledger_flag != 0` AND `transaction_type != 'generalVoucher'` (vendor / contractor / employee JVs are still saved with `ledger_flag` 1, so the type filter is what keeps them out; old rows need no data fix). JVs skip the "Insufficient Balance" check on save
- Party ledgers (vendor / customer / employee) do not filter ledger_flag, so JVs stay in them

### Ledger date filters (fixed 2026-11-19)
- Cash book / bank ledger (`bookForRange`): opening = debit - credit before Date From, rows in date order (`transaction_date`, `transaction_id`, unfiltered too), closing = opening + the range (the balance at Date To). A positive opening is shown in the Debit column; the Closing Balance row is always shown when filtered
- Customer ledger: opening / closing run the view's own row rule (`customerLedgerAmount()`: JV +/- cc_amount, payment + cc_amount|debit, delivery/other - debit + credit) over the rows before / in the range
- Payment balance check reads a bank as debit - credit (was inverted in `TransactionController::store`)

### Payroll (reworked 2026-11-13)
- `payrolls` (one per month Y-m: total_working_days, hours_per_day, overtime_multiplier, late_multiplier, payment_date, bank_id) + `payroll_items` (per employee: designation, gross, working/actual days, salary_for_days, overtime hours/rate/amount, late_minutes/deduction, temp_advance, fixed_advance, fixed_advance_deduction, remaining_fixed_advance, net_salary, ids of the 3 posted transactions). All logic in `PayrollRepository` (calculate / sheet / store)
- Formula: hourly = gross / employee's total days / employee's hours per day; salary for days = gross x (actual + leaves) / employee's total days (2026-11-21: the row's own Total days, not the header's); overtime rate = hourly x overtime multiplier; late deduction = late minutes/60 x hourly x late multiplier; net = salary for days + overtime - late - temp advance - fixed instalment (negative net is refused)
- Defaults in Settings > Company: `overtime_multiplier` (2), `late_multiplier` (1); default working days = month days minus Sundays. `company.work_hours_per_day` was REMOVED 2026-11-25 (client: no manual hours)
- Hours per day (2026-11-25): department Work In -> Work Out MINUS `heads.break_minutes` (`HeadRepository::workingHours()`, break entered as hours + minutes `break_hours` / `break_mins` on Settings > Heads > Departments, validated in HeadRequest: both times or none, break < shift; `breakLabel()`). No fallback: a department without times -> hours null, red "No working hours" on the sheet, no hourly wage; saving overtime / late hours > 0 for such an employee is refused. The break does NOT change late time / overtime. Migration 2026_11_25_000001 (NOT run by Claude: blocked, user runs it)
- Hours per day (2026-11-21, superseded above for the calculation): no header field any more. `PayrollRepository::hoursPerDay($employees)` = the employee's department Work In -> Work Out (heads.work_start_time / work_end_time, end <= start = night shift), else the Company default; computed server side on save and stored per line in `payroll_items.hours_per_day` (`payrolls.hours_per_day` dropped). The sheet shows it under each name (amber = default; red when a saved line used other hours)
- Attendance (2026-11-21): the Work Hours (/workTime) and Non Working Days (/workHoliday) pages are gone. Late time / overtime use only the department's Work In / Out (no grace time); employees of a department without them get a warning and no late / overtime. Non-working days: Sundays + company holidays (Work Holidays, 2026-12-07)
- Late time (user decision 2026-11-22) = late check-in (after Work In) + early check-out (before Work Out), e.g. 9-6 dept, in 9:15 out 17:00 = 1.25 h. `dailyAttendance` rows: `LATE_VALUE` (total min, used by payroll `monthTotals`), `LATE_IN_VALUE`, `EARLY_OUT_VALUE`; the attendance page shows the split under the late figure. Only on days with both punches
- Employee Give / Receive Loan entries carry `transactions.advance_type` = `temporary` | `fixed` (NULL on older entries = fixed loan). Sheet pre-fills temp advance = this month's temporary advances, fixed advance = open fixed loan (`openFixedLoan`), instalment = last payroll's
- 2026-11-19: each employee row has its own **Total days** (default the header's; since 2026-11-21 the salary is divided by it, so it sets that employee's daily / hourly rate), **Leaves** (`paid_leaves`, paid, not deducted: salary for days = gross x (worked + leaves) / own total days) and **late time in hours** (`late_hours`, 2 decimals; `late_minutes` still saved = hours x 60). All numeric inputs take 2 decimals (`decimal:0,2`). Only active employees (`employee_status` 1) are listed, plus inactive ones already in the month's saved payroll. The Edit sheet's Month can be changed: `PayrollRepository::update()` moves the payroll (old month + its postings removed, new month must be free)
- Overtime / late hours default from the attendance machine (user decision 2026-11-19): `PayrollRepository::sheet()` calls `AttendanceRepository::monthTotals()` (the month's dailyAttendance rows, department working hours) for employees not saved in the month's payroll; saved rows keep their values and show the machine figure ("Att. x") with a "Use attendance figures" button. Since 2026-11-19 also worked days = total days - machine absents (absent = working day, not Sunday / holiday, without any punch; single-punch day = worked, shown as "single"); counted only up to today AND the machine's last punch date (last download); no punch at all in the month = not synced -> full attendance + warning; an employee with no punches while others have them -> 0 worked + red "No punches". Leaves and advances are NOT read from attendance. Machine unreadable -> warning, manual entry. The attendance calculation lives in `AttendanceRepository::dailyAttendance()` (moved from AttendanceController)
- Saving posts: salary transaction (net, from the payroll bank) + Receive Loan deductions (temporary / fixed) with `bank_id` 0 and `ledger_flag` 0 (no effect on bank / cash balances). Re-saving deletes the payroll's own transactions and re-posts. Months saved before this (salary transactions only) show as "No breakdown" and are replaced when saved
- Work Holidays (2026-12-07, HR / Payroll > Work Holidays, `/work-holidays`, routes `holiday.*`, `WorkHolidayController` / `WorkHolidayRepository` / `WorkHolidayRequest`, Attendance policy permissions): company-wide paid holidays in the old `work_holidays` table (date_from / date_to / description; ranges may cross months, may not overlap, max 120 days). Everything works per calendar date: attendance rows on a holiday = DETAIL 'Holiday' + HOLIDAY_NAME (never Absent; punches ignored as on Sundays); payroll paid holidays of a month = holiday dates in that month that are not Sundays (`paidHolidayDays($month)`), so a 27 Dec - 5 Jan closure pays December's days in December and January's in January. Holidays stay INSIDE total working days (daily rate unchanged): salary for days = gross x (worked + leaves + `payroll_items.paid_holidays`) / own total days; absent = total - worked - leaves - holidays; machine default worked = total - absents - holidays. `paid_holidays` is always computed on save (capped at own total days), never from the form; validation: worked + leaves + holidays <= total. Saved payrolls keep their figures until re-saved (sheet shows "saved X" in red; holiday page flags "(payroll saved)"). Sheet UX (2026-12-07, operators were typing Worked = total so holidays counted twice): a Paid days column (worked + leaves + holidays / total, green at full), red row + "Max N ... Set N" link under Worked when too high, screen salary capped at full, Process refused in the browser for such rows; compact holiday line (names, dates in tooltip); explanations behind "How is the salary calculated?". Migration 2026_12_07_000001. Test: tests/Feature/WorkHolidayTest.php
- Total salary rounded to the nearest 10 (user request 2026-12-10): `PayrollRepository::calculate()` rounds only `net_salary` (`roundSalary`, half away from zero, never -0); the parts keep 2 decimals; the slip shows a "Round Off" line (`roundOff($item)` = net - parts); the sheet JS mirrors it (`round10`, tooltip with the exact amount); the "deductions more than salary" refusal uses the amount before rounding. Lines saved earlier keep their unrounded net until re-saved
- Attendance Summary (/asummary, reworked 2026-12-10): per employee `AttendanceRepository::rangeTotals()` (counted the payroll way: absents only up to `countedUntil()` = min(dto, today, last machine punch), later days worked; no punch at all = full attendance) + salary from `PayrollRepository::estimate($from, $to, $totals)` -> `calculate()` with the sheet's defaults (month's saved header days or month days without Sundays, temp advances in the range, loan instalment = last payroll's capped at open loan, leaves 0), or the saved payroll line (source 'payroll'). Salary columns only for a range inside one month. The old `salaryAdvance` query (`TransactionRepository::sAdvance`, a transaction type no longer created) and "Remaining = salary - advance" were removed
- Pay Remaining (user request 2026-12-10: the accountant pays employees one by one with only create permission): `payroll.pay` / `payroll.payStore` (`/payroll/{month}/pay`, `payroll_create`) show a started month with the already-paid employees locked (read-only, "Paid" badge) and the rest unticked; saving only ADDS lines (`PayrollRepository::pay()`), refuses an employee already in the payroll, uses the saved payroll's period (PayrollRequest merges it) and this payment's own date (yesterday / today) and bank on the posted transactions. Create never replaces a saved month (`PayrollRepository::create()`; `payroll.create` / `payroll.store` redirect to Pay Remaining); replacing is Edit (`payroll_edit`), which re-posts every line with the header date / bank. Info page and slip show each line's own paid date / account (from its salary transaction)
- Prints: `payroll.print` (month salary sheet, A4 landscape), `payroll.slip` (one employee, A5). Test: tests/Feature/PayrollTest.php

### Approved Qty Rule
When receiving purchase items, the **approved qty** (not ordered/delivered qty) is the quantity added to stock, and (D1, 2026-11-25) the only quantity the vendor is billed for: vendor balance (`VendorRepository::vendorWithBalance`), vendor ledger (`TransactionRepository::vDetail` / `vDetailFilter`) and its item narration use `approved_qty x price`. Gross received `quantity` is still used for "remaining to receive" (receive form, over-receipt check), the receipt summary on the purchase page, the material ledger and the dashboard's open purchases.

---

## ViewComposers
- **`PrintComposer`** — shares `$company` (first `Company` model record) to all print views automatically. Print templates do not need to pass company data manually.

---

## Date Display
- Display dates as DD-MM-YYYY with `formatDate($date, $default = '-')` / `formatDateTime()` (`app/helpers.php`); null/empty/0000-00-00 safe
- Never format form values, date inputs, date pickers or stored dates — those stay `Y-m-d`

## Decimal values (2026-12-02, owner request)
- Prices, quantities and amounts take any value with up to 2 decimal places (10.37, not only .25 / .50) everywhere: forms, validation, storage, calculations, screens, prints, Excel
- Storage: migration `2026_12_02_000001` makes the DOUBLE / DECIMAL(15,3) / BIGINT price, quantity and amount columns DECIMAL(15,2) (exact sums; values read as "10.00"). It stops without changing anything if a value has more than 2 decimals. Money columns (transactions, assets, payroll, freight) were already DECIMAL(x,2)
- Deliberately NOT 2 decimals: `product_materials.quantity` / `igroup_items.quantity` (per-piece ratios, e.g. 1/12 box per piece, used with CEIL; inputs `step="0.0000000001"`); `stock_items.work_wages` (VARCHAR, "|"-separated wage rates, may be ''); counts (packing carton numbers / pallets; packing list pieces per carton and total pieces ARE 2 decimals since 2026-12-18, migration `2026_12_18_000001`, box counts, pieces per box, ages, years, break hours / minutes); payroll days / hours keep their own trimmed display
- PTC planned quantity lives in `stocks.description` as `[QTY:n]`; n may have decimals, read with `/\[QTY:(\d+(?:\.\d+)?)\]/`
- `tests/Feature/DecimalValuesTest` guards the schema, the 2-decimal inputs and the purchase save / display

## Print System
- 28 dedicated print routes; all return Blade views (no PDF generation)
- Print views in `resources/views/print/` — self-contained with inline CSS
- `$company` and `$printContacts` (phone/email/website) are always available in print views via `PrintComposer`
- Default: portrait; landscape only for wide-column tables
- **Print = screen preview** (2026-12-16, user): side margins come ONLY from `.doc-body` / `.doc-header__inner` padding (14mm, vouchers 8mm). Never add body padding in `@media print` (it used to add another 14mm a side, so tables printed inward under the fixed header). `.page-frame` is `table-layout: fixed` so a wide table can't make the page wider than A4 (Chrome then shrinks the whole page); `.print-table` with 7+ columns may wrap headings; `.sign-row__line` shrinks (max 55mm). Header line = `.doc-header__rule`, 2px #a3afc0 (user asked for it a little bolder than the first 0.75px version), inset to the margins, same on screen and paper (was a 3px navy bar visible only in print). Gap under the header line ~11px: `.doc-body` padding-top 3mm on screen; in print 0 and the `.page-frame__header-space` spacer (header + 3mm) gives it on every page; vouchers 2mm
- **No footer.** Standard header (`print/header.blade.php`): logo left (46% column, 72px), title middle (13px), phone/email/website right. Each view sets `@section('doc_title', '...')`; never put a title inside the body. `doc_no` is no longer shown in the header (2026-11-11) - every print shows its record code in the body instead
- DataTable export context (2026-12-10, custom.js `exportContext`): a `tableExport*` table may carry `data-export-title`, `data-export-meta` (JSON [[label, value], ...]), `data-export-notes` (JSON [text, ...]), `data-export-footer="1"` (export tfoot totals) and `data-export-filename`; print shows the meta as a grid above the table and notes below (datatable-print.js), PDF as a 3-column block, Excel / copy as messageTop, CSV as leading lines. Used by Attendance (employee, designation, department, machine ID, duty, period, period totals) and Attendance Summary. Do not put context in an extra <thead> row: the exports drop it
- Print table columns size to content: `.print-table` cells ignore static `width` styles (`width: auto !important`); tables that must keep widths (blank forms filled by hand: PTC card, PTC template, gate pass, payroll sheet) carry `data-fixed-widths`. Column headings 10.5px (voucher 9.5px); keep headings short (Product, Material, Stock, Avail. QTY)
- **Standard print header = boxed grid** (2026-11-11, every print incl. vouchers): `.meta-band.meta-band--grid` of `.meta-field` boxes (`.meta-label` without colon + `.meta-value`), 3 per row (`--cols-4` for 4, `.meta-field--span2` / `--wide` for long values; the layouts' `widenLongMetaFields()` adds them automatically by value length). Customer/vendor details go in a `.party-block` (`--spaced` before a table), as on the Order and Purchase prints. `.meta-group` (display: contents) only groups fields in markup. The old two-column `document-info` / `info-section` / `info-row` header is gone; `info-section` is still used as a plain body-section wrapper (heading + table)
- Amount in words: 13px sans, semibold. Certification line ("CERTIFIED TO BE TRUE AND CORRECT "COMPANY"") stays on one line
- Settings > Company has no listing: `company` route redirects to `company.edit` of the single company
- Table titles: `<div class="table-title">`; sign-off lines: `.sign-row` / `.sign-row__field` / `.sign-row__line`
- Column titles are short (QTY, Price, Total). Numeric columns are right-aligned (`class="num"` on th and td); the layout script `alignPrintTables()` also right-aligns columns whose header looks numeric and copies each column's data alignment to its `<th>`
- Logo URL: `printLogoUrl($company)` (app/helpers.php) - company logo if the file exists, else assets/print-logo.png; built with asset() so it follows the request's base URL (app may run under a sub-folder, e.g. http://host:8080/ERP/public)
- Page JS must never use root-relative URLs (`'/company/data'`, `origin + '/assets'`): use `appUrl('path')` / `window.SmartERP` (baseUrl, logo, companyName, contacts), set in index.blade.php by `PrintComposer@layout`
- DataTables exports (`#tableExport`, public/assets/js/custom.js + datatable-print.js): every button exports cleaned cell text (`dtExportCell`: drops .dropdown-menu / .no-export / forms, takes the selected option); a cell can set `data-export="..."`; columns titled Action or with .no-export are skipped. Print = Blade-style header repeated on every page, no footer
- Transaction narration: `TransactionRepository::describe($ids)` -> type, party, narration, summary, cheque_no, note, details[label=>value] (cheque parsed from "Check No: x" in the description - there is no cheque column). Used by payment/expense/transaction lists, vouchers and transfer info. People ledger prints use `ledgerDescriptions($detail)` (purchases / returns / deliveries with items)
- Vouchers (`print.payment`, layout-voucher) print on a portrait A4 sheet, filling its top half (210 x 148.5 mm, `.half-sheet`, dashed cut line) so two fit on one sheet - NOT A5 landscape (user, 2026-11-11); payment, receipt, expense, adjustment, transfer (`transfer.print`) and the payroll slip use it
- Invoice bank details: `BankRepository::printDetails($bankId)` (includes `bank_name` from heads) + partial `print/partials/bank-details`; modal options from `bankOptions.blade.php`

## Freight Charges (2026-11-10)
- `deliveries.freight_charges` (order currency, default 0) entered on the delivery add/edit form
- Customer ledger delivery debit = items (order price × delivered qty) + that delivery's freight (`TransactionRepository::cDetail/cDetailFilter`, `customerFreight()`)
- Commercial invoice shows Items Total, Freight Charges, and Grand Total including freight
- `company.fi_no` = default FI No (Settings > Company); a delivery's own `fi_no` overrides it on the commercial invoice

## Commercial Invoice (2026-11-11)
- `delivery.commercial` (print of one delivery), options from the modal on deliveryInfo via query string, validated by `CommercialInvoiceRequest`: hs_code, selling_type, uom, bank_id, statement_of_origin, `fi_no`, `payment_percent`
- FI No priority: modal `fi_no` > delivery's `fi_no` > `company.fi_no` (resolved in `DeliveryController::printCommercial`)
- `payment_percent` (0 < x <= 100, empty = 100): items stay at full price; totals show Invoice Value + "Payment Due (x% of Invoice Value)" incl. freight. 100% = the original layout. Proforma invoice (`order.proforma`) is separate and untouched
- Combined invoice = a multi-order delivery. **Multi-order delivery lines are one row per order** (add/edit forms post `line_order_id[]` aligned with `quantity[]`; container rows post ""), stored in `stock_items.order_id`. Same article on 2 orders = 2 lines. `allocateStockOut` limits such a line to its order's batches + free stock; `markLineOrders` keeps a valid explicit line order
- Line price = `order_items` of `COALESCE(stock_items.order_id, stocks.order_id)` in `StockItemRepository::delivery()` (also returns `line_order_no`) and in customer ledger (`TransactionRepository::cDetail/cDetailFilter`). Invoice shows an Order No column when lines span >1 order
- Legacy multi-order lines with NULL order_id show on the first order's row in the edit form and take that order on save

## Assets & Liabilities (2026-11-21)
- One table `assets` for both registers: `kind` = 'asset' | 'liability' (global scope on `Asset` / `Liability extends Asset`, set on create). Entries with the same `asset_name` = one asset / liability; balance = SUM(debit) - SUM(credit) (debit = increase, credit = decrease). Entry types + sign + money direction: `Asset::TYPES` / `Liability::TYPES` (`money` 'out' / 'in' / null = can never move money)
- Optional money effect ("Affects cash / bank"): `bank_id` (0 = cash, NULL = no money) and `transaction_id` -> a transaction with transaction_to = transaction_type = the kind, payee_id = the entry, debit = received / credit = paid; it shows in the cash book / bank ledger. Editing the entry updates / removes it, deleting the entry deletes it; the transaction itself cannot be deleted from Transactions (blocked in `TransactionRepository::deletionImpact`). Its View button goes to `asset.entry` / `liability.entry` (redirect to the ledger)
- Guards in `AssetRepository`: a decrease cannot take the balance below 0; a payment cannot exceed the cash / bank balance. Same repository for both (`LiabilityRepository extends AssetRepository`), screens in `AssetEntryController` (AssetController / LiabilityController only give labels), shared views asset / assetInfo / addAsset / editAsset + partial assetForm, `AssetRequest` (kind from the route name). Ledger URL: `asset.show` / `liability.show` with `?name=`. Permissions `liabilities_*` (LiabilityPolicy)
- Prints (2026-11-22, need the register's show): `asset.print` / `liability.print` (`print/asset-ledger`; `?name=` = one ledger, none = every name grouped with its own running balance + grand total; button on the list and ledger pages) and `asset.entry.print` / `liability.entry.print` (`print/asset-entry`, half-page voucher like print.payment: Payment / Receipt Voucher when cash / bank moved, else Journal Voucher; voucher no `AST-0001` / `LIA-0001`; double entry asset up = Dr asset, liability up = Cr liability, counter = cash / bank account or the entry type; print button on each ledger row)

## Material price field removed (2026-11-22)
- Add / Edit Material no longer have a price input (user request): prices are set per vendor (party prices). `materials.cprice` stays = last purchase / processing price (purchases and MProcess still write it; 0 for a new material); shown as "Last Purchase Price" and still used for BOM material cost and stock value. `updateFromForm` never changes it; old opening / edit rows stay in material_price_logs

## Customer prices (2026-11-21)
- The customer page (customer.show) lists the prices the customer bought at: per product size (last price + order, lowest, highest, orders, qty) and the full order-line history (`OrderItemRepository::customerPriceHistory / customerPriceSummary`, non-cancelled orders). The product page's Price History tab no longer has the old Sale Price History table; since 2026-11-21 it shows the customer price register instead (see "Vendor / customer prices")

## Vendor / customer prices (party prices, 2026-11-21)
- `party_prices` = current price of one item for one vendor (`party_type` vendor, buying) or customer (customer, selling, in the customer's currency). Item = `material_id`, or `product_type_id` + `stage_id` (unused keys 0; unique per party + item). `party_price_logs` = every change (old_price NULL = first price, price NULL = removed; source manual | purchase | order | backfill | removed; doc_id = purchase / order). All logic in `PartyPriceRepository`
- Set by hand on /material/{id} and /product/{id} (Price History tab, VENDOR prices only), partial `partyPrices` (current table + history table). Customer (selling) prices are set / shown ONLY on the customer page (user decision 2026-11-22, same as 2026-11-21: no selling prices on the product page). Vendor section only with purchases access; setting / removing (`partyPrice.store` / `partyPrice.destroy`, PartyPriceController) needs Purchase create|edit (vendor) or Order create|edit (customer)
- Documents move the price: `PurchaseController` store/update -> `syncPurchase()`, `OrderController` store/update -> `syncOrder()`. Any different price (higher OR lower) becomes current. On edits only lines that are new, changed price or moved to another party count (`snapshot()` before the save), so re-saving an old document never overwrites a newer price. Material-processing lines are ignored. Sync failures are logged, never undo the document
- Purchase / order add+edit forms: read-only "Vendor Price" / "Customer Price" box (partial `partyPriceField`, AJAX `partyPrice.lookup`) with a "Use" link that copies it into Price; for products it waits for the stage (ajaxPS) and lists other stages' prices when the chosen stage has none
- Deleting a vendor / customer / material / product deletes its prices + history (cascade in their deletionImpact)
- 2026-11-22: also entered / listed per party: vendor page "Buying Prices" (purchases access) and customer page "Selling Prices" (partial `partyPriceList`, `partySection()`), with Set Price + Price Change History (partial `priceChangesTable`, `changes()`). Dashboard: "Recent Purchase Price Changes" (purchases access) / "Recent Selling Price Changes" (customers access), latest 10. As of 2026-11-22 party_prices was still EMPTY (prices:backfill not run)
- 2026-11-24 (client feedback): vendor page Set Price lists ONLY the vendor's items (`vendorItemIds()`: vendors.material_id / product_id '|' lists from Edit Vendor + materials.vendor_id = vendor + items already priced); no linked items -> hint to Edit Vendor. Saving an item that already has a price shows a confirm pop-up with the last price (client-side, `$priceMap` in partyPriceList / partyPrices); each price row has Edit (pre-fills the form). The server still accepts any item (purchases set prices for any item)
- Price list print: `/print/party-prices/{vendor|customer}/{id}` (`partyPrice.print`, view print/party-prices, `printData()`); customer = show Customer, vendor = show Vendor + access Purchase. Button "Print Price List" on the party page
- Price Change History page: `/reports/price-changes/{vendor|customer}` (`partyPrice.changes`, view priceChanges, `changeLog()` paginate 50, filters item (product:/material:), party_id, user_id, dfrom/dto via PriceChangeFilterRequest; options = only values present in logs, `changeFilterOptions()`). Access: vendor = access Purchase, customer = access Customer. Linked from Reports menu, dashboard "View All", party pages. History tables on party / material / product pages also have in-browser filters (`.js-table-filter` in custom.js, `priceChangesTable` param `filters`)
- Existing data: `php artisan prices:backfill [--dry-run]` replays purchases / non-cancelled orders oldest first (history dated by document date) and adds an 'opening' wage history row per product_costs row; skips items / wages already present

## Product wage history (2026-11-21)
- `product_cost_logs`: every change of a product_costs row (general / employee / vendor = contractor wage): old_amount, amount, action added | changed | removed | opening. Written by `ProductCostRepository::store/update` (update re-saves every row; only real amount changes are logged)
- Employee page and contractor page (partial `personWages`): own wage per product + work head vs the general wage, last change date, and the person's wage change history (`personWages()`, `wageHistory()`). Product Costing / Wages tab shows the product's wage history. `product_cost_logs.table_name` uses utf8mb4_general_ci to match product_costs
- Deleting an employee / contractor deletes their own wage rates + history
- Deleting an employee also deletes their `salaries` rows (own salary rate + history) and opening balance entry (any amount). Until 2026-11-26 `salaries` rows blocked the delete, and every employee has one, so no employee could be deleted. Still blocking: payroll items, stock records, machines, non-opening ledger transactions, bank accounts

## Separate issuance permissions (2026-12-15, user decision)
- Machine Material Issuance (`machine_issuances_*`, `MachineIssuance` model = stocks with status 4, `MachineIssuancePolicy`) and General Issuance (`general_issuances_*`, `GeneralIssuance` = status 12, `GeneralIssuancePolicy`) no longer use PTC & Issuances (`issuances_*`). Listed separately under Roles & Permissions > Production & Stock
- Shared /issue endpoints pick the policy by document kind: `StockController::store` (machine_id, no issue_id), `update` (issuanceKind machine), `deleteCheck` / `destroy` (`deletePolicyTarget`); machine show / edit / print 404 for any other document; machine photos deleted with machine_issuances_edit
- Migration 2026_12_15_000001 copies each role's issuances_{action} to both new modules so nobody lost access; remove per role in Settings

## Wages lines (2026-12-15)
- A received line earns wages only when a work log was picked and a rate was found: `StockItem::whereEarnsWages()` (work_logs not '0'/'' and work_wages not '0'/''/NULL). Used by /wages, Wages Info, employee ledger, contractor ledger + balance; receiving with work log None never shows wages
- `work_logs` = pipe-separated head ids: Product Stage heads (type 12) on PTC receivings, Product Costing heads (type 14) on older ones. Show names with `HeadRepository::getByIds` (any type), never a type-14-only list (that left Work Done blank)

## Cash / Bank Balance details (2026-12-24)
- /cashBalance and /bankBalance/{id} show Voucher No + the Transactions page's details (party, summary, detailed type) via the partial `transactionDetailCell` (needs `$details` = `describe()`); prints carry one-line narration (data-export) and account / period / balance (data-export-meta). Use `{{ json_encode(...) }}` in attributes, not `@json` (it splits on commas)

## Employee ledger (2026-12-23)
- Screen (employee.detail) and print (employee.ledger.print) share `EmployeeController::ledger()`: same rows, same balance (the screen used to skip salary in its balance, the print counted it)
- Owner: salary is paid in full for what is owed (advances / loans are separate entries), so a salary paid must leave the balance as it was. Each `salary` transaction is shown as a pair: "Salary owed" (Credit column, built on the fly, type `salaryDue`, no transaction) + the payment (Debit column). No rows are stored for the owed side; amount = credit, or debit on older entries
- Period filter: the opening balance leaves salary out (the pair nets to 0) and now includes wages earned before the period (were missing)

## Wage slip numbers + Paid Wages (2026-12-21)
- Every wage payment (`transactions.transaction_type` = wages, employee or contractor) has its own number `wage_slip_no` = `WS-{YYMM}-{NNN}` (`DocumentNumbers::nextWageSlipNo()`, unique), set by `TransactionRepository::store()` / `update()` only (not fillable, never from the form). An edit keeps it; a payment changed to Wages gets one; changed away from Wages it is kept in the column but not shown
- Show it with `wageSlipNo($row)` (null unless wages). `describe()` puts it in `details` ("Wage Slip No") and the narration, so lists, ledgers and prints carry it; the wages voucher print is titled "Wage Payment Slip". The voucher number (SLE- / TXN-) stays. Not to be confused with the "Wages Slip" of a work receipt (wages earned, `print/wages`)
- HR / Payroll > Paid Wages (`/paid-wages`, `paidWages`, `PaidWagesController`, `transactions_access`): own page, 25 a page from the database, filters date / person / slip no, total over all matches. Kept off /wages on purpose (owner: performance)
- Migration `2026_12_21_000001`, then once `php artisan wages:number-slips` (`--dry-run`) numbers the older payments, in the month they were paid

## Vendor balance (2026-11-21)
- /vendor Balance = the ledger's (vendor.detail): received purchases (approved qty x price, D1 2026-11-25) - purchase returns + SUM(debit - credit) of all vendor / contractor transactions of the vendor (`VendorRepository::vendorWithBalance`). It used to add credits and drop wages / contractor rows
- /contractor Balance (2026-12-14) = the contractor ledger's: same formula + wages of received work (`VendorRepository::contractorWithBalance`; `contractorWageLines()` + `wageAmount()` are shared with the ledger, never copy them)

## Deletion (2026-11-15)
- Every module deletes through one flow: `GET {module}/{id}/delete-check` (JSON) -> confirmation dialog -> `DELETE {module}/{id}` with `confirmed=1`. Routes are named `{module}.deleteCheck` / `{module}.destroy` (stock documents: `stock.deleteCheck` / `stock.destroy` on `/stock-record/{id}`; users / roles: `user.*`, `role.*`; payroll by month; work hours: `work.destroy` `/work/{time|holiday}/{id}`)
- Repository `deletionImpact($id): App\Support\DeletionImpact` lists **blockers** (other records that use it: delete is refused) and **cascades** (its own rows deleted with it: items, images, its opening balance entry, linked transfer half...). `delete($id)` performs it. Controllers: `$this->authorize('delete', ...)` then `deletionCheckResponse()` / `runDeletion()` (trait `HandlesDeletion` on the base Controller: refuses when blocked or not confirmed, wraps the delete in a DB transaction, writes an activity-log entry `log_name=delete`)
- Rule of thumb: master data (customers, vendors, products, heads...) is deletable only while nothing references it; documents take their own lines with them but are refused while a later document depends on them (order -> deliveries / PTCs / purchases / payments; delivery -> returns; purchase -> receivings / payments; receiving -> returns; issuance -> receivings; PTC -> receivings / releases)
- Stock-ins (receivings, delivery returns, issuance receivings) are refused when removing them would make material, product (per size + stage) or batch stock negative: `StockItemRepository::stockInRemovalShortfalls($stockIds, $receiveMaterialIds)`, checked again inside the delete (throws `DeletionBlockedException`, rolled back)
- Helpers: `StockRepository::purge($stockIds)` (lines + batch allocations + images + rows; refuses stocks row 1 = opening stock), `StockBatchRepository::deleteUnused($sourceType, $sourceIds)`, `ImageRepository::deleteFor($table, $ids)`, trait `Repositories\Concerns\ChecksReferences` (`refCount`, `refExamples`)
- Never deletable: stocks row 1, system heads (`heads.action = 1` and `HeadRepository::SYSTEM_HEAD_IDS` 39, 40, 61, 96, 101, 105, 585, 814), the Admin role, your own user, the last admin, a user who created delivery returns / packing lists (their `created_by` FKs are ON DELETE CASCADE), payroll-posted transactions, automatic bank charges and delivery expenses (deleted with their parent)
- UI: `@include('deleteButton', ['url' => ..., 'check' => ..., 'label' => ...])` inside `@can('delete', Model::class)`; `custom.js` handles `.js-delete-record` with SweetAlert and submits `#deleteRecordForm` (index.blade.php)

## Activity Log (2026-12-11, owner request: who did what)
- Every create / update / delete through Eloquent on 38 main models is logged by trait `App\Models\Concerns\LogsChanges` (Spatie `LogsActivity`, logAll minus timestamps / password, only dirty columns on update, empty logs skipped). Models that already had their own Spatie options keep them (User, PartyPrice, StockBatch, StockBatchTransfer, WorkHoliday). Deletes also get the `HandlesDeletion` entry (log_name `delete`, event `deleted`, cascades); logins / logouts via `App\Listeners\LogAuthActivity` (log_name `auth`)
- `App\Support\ActivitySubjects`: per model the module (= log_name), label, reference column, view route + ability, and `parent` [document, fk] for lines (order line -> order...). `tap()` writes `activity_log.parent_type` / `parent_id` (migration 2026_12_11_000001, which also adds permissions `activity_log_access` / `activity_log_show` for Admin); skipped while the columns do not exist, so saves never fail. `pages()` maps record pages (route names) to the records whose history is shown
- Query-builder writes (`DB::table()->update/delete`, mostly child rows during deletes) are NOT logged per row; the delete entry covers them
- Screens: Settings > Activity Log (`activityLog.index` / `activityLog.show`, `ActivityLogController`, `ActivityLogRepository`, policy `ActivityLogPolicy` on `App\Models\ActivityLog extends Spatie Activity`), filters user / module / action / dates / text / record (`?record=Order:12`). History block under every mapped record page: `@include('activityHistory')` in the main layout + `ActivityHistoryComposer` (by route name). Everyone who opens the page sees "Created by ... / Last change ..." (falls back to the record's `created_by` / timestamps for older records); the change list needs `activity_log_access`
- Display: ids shown as names (`LOOKUPS`; `order_id` only where it means an order), times in Asia/Karachi (stored UTC), customer name / contact fields shown as "hidden" without Gate `customer-names`. Test: tests/Feature/ActivityLogTest.php

## Permissions (audited 2026-11-16)
- Only policies decide. The single role rule: `Gate::before` in AuthServiceProvider lets the system Admin role (id 1) pass everything; policies themselves have no role checks. The Admin role is locked to all permissions in the role editor
- 123 permissions in the test copy (2026-11-26; live database not checked), `{module}_{action}`, actions access (list + menu) / show (view, print, export) / create / edit / delete. Labels, sections and descriptions: `App\Support\PermissionCatalog` (also used by the role editor partial `rolePermissions.blade.php` and the roles list summary)
- Dependency rule applied on every role save (`AdminRepository::syncPermissions` -> `PermissionCatalog::normalize`): any permission of a module adds its `_access`; `_edit` adds `_show`. The editor ticks them live. Migration 2026_11_16_000001 applied it to existing roles and removed 11 dead permissions (stocks_create/delete, reports_show/create/edit/delete, attendance_show, heads_show, categories_show, users_show, roles_show)
- Cross-module needs: party ledgers (customer / vendor / contractor / employee) need the party's View AND transactions_show; Cash Balance and bank ledgers need transactions; prints / Excel exports need the module's show
- Views: every link / action is wrapped in the check of its target route (`@can` or `@if(auth()->user()->can(...))`); `tests/Feature/RoleLinkCrawlTest.php` crawls the app as each real role and fails on any visible link answering 403 / 500
- Only an administrator can give the Admin role, edit or delete an administrator account (AuthController::guardAdminRole, UserRepository::deletionImpact)
- Known limitation: FormRequest validation runs before the controller's authorize(), so an unauthorized request with invalid input gets a validation redirect instead of 403 (nothing is saved either way)

## Attendance machine (2026-11-15)
- ATT2000.mdb read via PDO ODBC (Microsoft Access driver) in `AttendanceRepository::machinePunches()`. Path = `company.attendance_db_path` (Settings > Company > Attendance Machine), default `config('attendance.default_path')` = `public/resources/att2000.mdb`; relative paths are under the project root. Must be an existing readable .mdb / .accdb; optional allow-list `ATTENDANCE_DB_ALLOWED_DIRS` (";"-separated) in .env
- Employee `attendance_id` = the device's machine number = `USERINFO.Badgenumber` (joined to `CHECKINOUT.USERID`), compared without leading zeros
- Day pairing: first punch = check-in, last punch = check-out (CHECKTYPE is unreliable: staff press IN in the evening); punches within 120 s count once; a lone punch is in or out by CHECKTYPE. Late time only on days with both punches (existing rule). Employees without a machine number and numbers shared by several employees are listed as warnings; the employee filter uses employee_id
- Only salaried employees (employee_type_id 39), as before
- Department working hours (2026-11-19): `heads.work_start_time` / `work_end_time` on department heads (type 3, Settings > Heads, `HeadRepository::DEPARTMENT_TYPE`). Late time = check-in after the department start (no grace time); overtime = check-out after the department end (end <= start = next day). A department without hours gets no late time / overtime and a warning (the Payroll > Work Hours fallback was removed 2026-11-21). Attendance and summary show late and overtime in hours (2 decimals)

## Product Purchase Ledger (2026-11-19)
- `product.ledger` (`/productLedger`, Reports menu, `ProductController::ledger`, view `productLedger`): like the Material Ledger, for products. Rows from `ProductRepository::purchaseLedger()`: purchase receipts (approved qty), purchase returns, general-stock product / component lines (ptc_virtual 0; stock_type 1 in / 2 out, labelled Opening / Delivery / Delivery Return / PTC Release / PTC Issuance / Issuance / Receive Issuance). With one size selected: opening (before Date From) + running balance, which ends at the `pStock()` figure

## Journal Voucher Expense Head (2026-11-15)
- `transactions.expense_head_id` (nullable FK to heads, SET NULL), only on journal vouchers, must be a head of type 7 (Expenses). A label only: never changes debit / credit / cc_amount / ledger_flag. Shown on the JV listing, detail page and voucher narration (`describe()` details 'Expense Head')

## Invoice Excel export (2026-11-15)
- `delivery.commercial.excel` / `order.proforma.excel` (same query options as the prints), buttons in the commercial / proforma modals. Built by `App\Exports\InvoiceSpreadsheet` (phpoffice/phpspreadsheet) from the same data method the print uses (`DeliveryController::commercialInvoiceData`, `OrderController::proformaData`)
- Workbook header (2026-11-19): logo + contact lines + title only; the company name and address are not written (user request); rows 1-3 keep their height
- All invoice figures come from `App\Support\InvoiceTotals` (print views destructure `$totals`); the workbook uses live formulas (line = QTY x Price, sums, grand total, payment due) whose values equal those figures

---

## Reports menu names / URLs (renamed 2026-11-22; route names unchanged, old URLs 301-redirect with query)
| Menu / heading | URL | route name | shows |
|---|---|---|---|
| Issuance Report | /reports/issuance (+/print) | stock.daily | stock issued out, by date / worker / order (today by default) |
| Receiving Report | /reports/receiving (+/print) | rstock.daily | products received back, by date / worker / order |
| Material Stock Ledger | /reports/material-ledger (+/print) | material.detail | material purchases, returns, stock in / out |
| Product Stock Movements | /reports/product-movements | product.ledger | every product stock movement with running balance (was "Product Purchase Ledger") |
| Purchase Price History | /reports/purchase-prices | purchase.ledger | vendor price comparison + every purchase line of one material / product (was "Purchase Ledger", /pLedger) |
| Stock Requirements | /reports/stock-requirements | reports.product.stock.requirements | shortfall of confirmed orders |
| Product Stock Forecast | /reports/product-stock-forecast | reports.product.stock.ledger | current stock + PTCs in progress - open orders (was "Product Stock Ledger") |

## Purchase Ledger by item (2026-11-19)
- Reports > Purchase Price History (named "Purchase Ledger" until 2026-11-22) = `/reports/purchase-prices`, old URL `/pLedger` 301-redirects (`purchase.ledger`, GET `?item=material:{id}|product:{id}&dfrom&dto`, searches on the Search button only; `ReportController::purchaseHistory`, view `reports/purchase-history`; access: purchases access OR reports_access): vendor price comparison + every purchase line of the item. It replaced the old Purchase Ledger (all purchases / returns / vendor payments with a running balance; PurchaseController::purchaseLedger / printPurchaseLedger, TransactionRepository::pLedger / pLedgerFilter, views purchaseLedger + print/purchase-ledger) at the user's request 2026-11-19
- Data = the same queries as the Price History on the item pages: `PurchaseItemRepository::materialPriceHistory` / `productPriceHistory` (optional dates, `received_qty` = SUM approved_qty) and `vendorComparison()` (per vendor: purchases, qty, received, lowest / highest / qty-weighted average / last price + date; processing lines left out; cheapest last price first). Partial `purchaseVendorComparison` is shown on the report, /material/{id} and /product/{id} (Price History tab)
- The Vendors page only lists materials / products assigned on the vendor profile, not purchases

## Stabilisation 2026-11-25 (audit of 2026-11-25, report not kept in the repository; owner decisions D1-D13)
- **Tests:** only on DB `smarterp_test` (guard in tests/TestCase.php; docs/TESTING.md); all files `DatabaseTransactions`
- **Uploads:** `App\Support\Uploads` (images jpg/jpeg/png/gif 5 MB, no SVG; product files pdf/images/doc(x)/xls(x) 10 MB); random names, content extension; `public/resources/.htaccess` denies scripts and .mdb/.sql; `public/.htaccess` denies .mdb/.sql
- **Issuance header:** `StockRepository::issuanceHeader()` decides stock_type / stock_status / table_name (issuance 2/0/employee|vendor, machine issue 2/4/employee, receipt 1/1|2/parent's); `/issue/{id}` edits only those kinds (`issuanceKind()`, else 404). Delivery control columns `Delivery::STOCK_HEADER`; delivery edit uses the delivery's own stock row. Status links (deliveryStatus, receiveStatus) are POST with allowed lists
- **Stock formula:** one set of builders in StockItemRepository (`returnsPerReceiptLine`, `materialReceiptTotals`, `productReceiptTotals`, `productStockAggregate`, `pStock(?ids)`); `pStockGet` / `pStockByProductType` / `pStockForProductTypes` / `orderStatus` compute only the sizes asked for. `StockItem` stores "no component" as NULL (mutator)
- **Material stock-outs** (issuance, machine issue, PTC create/edit/issue, MProcess, adjustment decrease): `lockMaterials()` first, `assertMaterialsAvailable()` after the lines (`MaterialStockException` extends `StockBatchException`)
- **Receipts** (`ReceiveRepository::saveReceipt`): purchase lines locked; approved + rejected + pending = received; total received per purchase line <= ordered (D2, only raised lines are checked); lines with returns cannot be lowered / dropped, used stock cannot be removed (`stockInRemovalShortfalls` 3rd param = partial quantities)
- **Purchases / MProcess:** received lines keep item, price, quantity >= received (`PurchaseItemRepository::assertReceivedLinesKept`); a received MProcess keeps its lines (header-only edits); MProcess line rewrite also removes its old `mprocess` stock rows
- **Orders:** delivered lines keep price, quantity >= delivered, cannot be removed; customer fixed once delivered (`OrderRepository::assertDeliveredLinesKept`). Status table `Order::TRANSITIONS`: Draft→Confirmed|Cancelled; Confirmed→Dispatched|Delivered|Cancelled; Dispatched→Delivered; Dispatched / Delivered need a delivery; Cancelled needs no delivery and no reserved stock; moving back = re-open, admin only (`OrderPolicy::reopen` false, Gate::before). New orders start Draft or Confirmed. Applied in the status menu and the delivery form. Server-side over-delivery check `assertNotOverDelivered` (F-40)
- **Money:** payments + bank charges, transfers (4 statements) and edits in one transaction; `lockMoneyAccounts()` (bank rows; cash = the `company` row) before the balance check; edits re-check the balance with their own old amount available (`balanceEffect`); `TransactionRequest` / `TransactionUpdateRequest` (allowed transaction_to → type pairs `TYPES_BY_PARTY`, amount > 0, bank 0 or existing)
- **Numbers:** `App\Support\DocumentNumbers` (MAX + 1 FOR UPDATE inside the save, Asia/Karachi; formats unchanged); issuance and PTC numbers are assigned by the server, not the form. UNIQUE order_no / job_no / delivery_no (migrations 2026_11_25_100001-3); UNIQUE stock_no migration 100004 is in `database/migrations/deferred/` (2026-12-07; it stopped every newer migration): run with --path only after Q20 + DATA_FIXES F
- **Numbers, every series (2026-12-17):** a duplicate purchase number came from `P{YYMM}` + COUNT(this month) + 1 after a purchase was deleted. Now every auto number is highest + 1 via `DocumentNumbers` and assigned on save, never taken from the form (the form shows a preview): purchase `P{YYMM}{NNN}`, receiving `R{n}-{purchase_no}`, purchase return `Return{n}-{receive_no}`, delivery return `DR-{YYMM}-{NNN}` (one series for all deliveries, was per delivery), customer CU, employee E, vendor V, contractor C, material M, machine M (4 digits), PTC issuance / receipt / release. `DocumentNumbers::saving()` runs the save's transaction and re-runs it with a fresh number on a unique-index clash (no "Duplicate entry" for the user). Tests: NumberingTest, DocumentNumbersRetryTest
- **Security:** login throttled 5 / minute per email + IP; logout invalidates the session; Reset Test Data in Settings for ONE user only, the main admin account (2026-12-15: `super_admin` middleware + `reset-test-data` gate, which Gate::before does not pass for other admins; not a role permission). The ALLOW_DATA_RESET switch was removed 2026-11-25 at the user's request
- **Dashboard:** Low Stock = product sizes whose /stock total (all stages but Rejection 105) < 50, from one `pStock()`; Expense This Month = credit - debit; Running PTCs one row per PTC, with an Order column (job no, "Default PTC" when none) and the same DataTables search / sort / column reorder as the Orders / Purchases tables (`.js-dashboard-table`, id dashboardPtcs). Receipt print status = purchase fully received as of that receipt (1) or partially (2)
- **Indexes** (migration 2026_11_25_100000): stock_items(stock_id), (product_type_id, stage_id), (material_id); stocks(ptc_id), (issue_id), (order_id), (table_name, stock_type); transactions(transaction_to, payee_id), (bank_id), (transaction_date)
- Owner follow-ups: docs/OWNER_ACTIONS.md, docs/DATA_FIXES.md, docs/BACKUP.md; open questions in docs/AUDIT_QUESTIONS.md (Q25 onwards; the texts of Q17 and Q19-Q24 were not kept in the repository)

## Key DB Tables
```
users, roles, permissions, permission_role
customers, vendors, employees, companies
orders, order_items
deliveries, delivery_returns, delivery_return_items
packing_lists, packing_cartons, packing_carton_items
purchases, purchase_items
receives, receive_materials (ReceiveMaterial)
returns, return_materials
stocks, stock_items, igroups, igroup_items, mprocess
products, product_materials, product_costs, product_types
materials, machines, categories, heads, head_types
transactions, banks, assets
salaries, attendances, work_times (unused since 2026-11-21), work_holidays (Work Holidays since 2026-12-07)
images, sessions, cache, jobs
```

---

## Dev Environment
- **URL:** http://05_smarterp.test (XAMPP local)
- **DB:** MySQL, database `smarterp_erp` (DB_DATABASE in .env); tests use `smarterp_test` (docs/TESTING.md)
- **Debug:** Enabled (local)
- **Timezone:** UTC, hard-coded in config/app.php (an `APP_TIMEZONE` key in .env is not read by Laravel 10); document numbers use Asia/Karachi explicitly
- **Git:** `main` is stable; use feature branches for changes
