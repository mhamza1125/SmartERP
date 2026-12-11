# SmartERP — Claude Working Rules

## 1. Architecture Rules
- Follow the **Repository Pattern** strictly — controllers call repositories only, never Eloquent directly
- Repositories implement `GlobalInterface`; any new repository must define all 5 contract methods
- Use **FormRequests** for all input validation — never validate inside controllers
- Use **Policies** for authorization — never hardcode permission checks in controllers
- Business logic belongs in repositories (or dedicated service methods), not in controllers
- **Models have no Eloquent relationships defined** — all joins and related-data fetching happen inside repository methods; do not add `hasMany`/`belongsTo` calls without explicit instruction

## 2. GlobalInterface — Required Methods
Every repository must implement these five methods:
```php
public function all();
public function get($id);
public function store(array $data);
public function update($id, array $data);
public function delete($id);
```
Add domain-specific methods beyond these five as needed in each concrete repository.

## 3. Controller Conventions
- Controllers are thin: validate (FormRequest) → authorize (Policy) → call repository → return view/redirect
- Use `$this->authorize('action', $model)` with the relevant Policy — never inline permission checks
- Flash messages: use `->with('success', '...')` or `->with('error', '...')` on redirects
- Always redirect using named routes: `redirect()->route('order.index')`
- Keep controllers under 200 lines; extract excess logic to the repository

## 4. Repository Conventions
- Repos live in `app/Repositories/`; named `{Entity}Repository`
- Inject via constructor or resolve from the container — never `new SomeRepository()` inline
- Return Eloquent models or collections — never raw arrays from `DB::select()`
- Use local model scopes for reusable query filters (e.g., `scopeActive`, `scopeByStatus`)
- Handle all joins and related-data fetching here (since models have no relationship methods)

## 5. Model Conventions
- Models live in `app/Models/`; singular PascalCase names (`OrderItem`, not `OrderItems`)
- Always define `$fillable` — never leave both `$fillable` and `$guarded` empty
- Do not define Eloquent relationship methods on models unless explicitly instructed
- Soft deletes only if the table has a `deleted_at` column; never add it without a migration
- Custom primary keys (non-`id`) must be declared: `protected $primaryKey = 'igroup_id';`

## 6. View / Blade Conventions
- Views in `resources/views/`; flat CRUD naming: `add{Entity}.blade.php`, `edit{Entity}.blade.php`, `{entity}Info.blade.php`, `{entity}Detail.blade.php`
- Always extend a `Template/` layout — never duplicate header/sidebar/footer HTML
- Do not create duplicate templates — extend or `@include` existing partials
- JS goes at the bottom of each blade file in the appropriate `@push('scripts')` section
- Use DataTables for all listing/index tables; enable server-side processing when dataset exceeds ~500 rows
- No inline `<style>` blocks in regular views — exceptions allowed only in print views

## 7. ViewComposer Usage
- `PrintComposer` automatically injects `$company` into all print views — do not pass it manually
- Add a new ViewComposer only for data that must be shared across many unrelated views
- Register new composers in the relevant ServiceProvider — never in controllers or route files

## 8. Print / Report Rules
- Print views go in `resources/views/print/` with their own minimal self-contained layout
- Print views may use inline CSS — this is the only context where it is acceptable
- Default orientation: portrait; use `@page { size: landscape; }` only for wide-column tables
- `$company` is always available in print views via `PrintComposer` — no need to fetch it
- Always use `asset('path')` for logo and image paths — never hardcode absolute paths
- Format all monetary values via `NumberHelper` — never format currency manually
- Report views go in `resources/views/reports/`

## 8a. Decimal Values (prices, quantities, amounts — 2026-12-02)
- Up to 2 decimal places, any value (10.37 as well as 10.50); whole numbers display with `.00`
- Inputs: `<input type="number" step="0.01">` with a `min` that is a multiple of 0.01 (the browser counts steps from `min`: `min="0.001"` would refuse 10.37). Only counts (cartons, pallets, ages, years, minutes) and per-piece ratios keep other steps
- Validation: `numeric|...|decimal:0,2`
- Storage: `DECIMAL(15,2)` for new price / quantity / amount columns, never DOUBLE or INT
- Calculations: round results to 2 places (`round($price * $qty, 2)`); never `(int)` a price, quantity or wage; compare stock with the existing EPSILON tolerances
- Display: `number_format($value, 2)`; inside an input `value=""` or a `data-` attribute use `number_format($value, 2, '.', '')` (no thousands separator); in error messages a trimmed number ("only 10 left") is fine
- JS (`public/assets/js/custom.js`): read numbers with `erpNumber()` (accepts "1,234.50"; never `parseInt` for a quantity or price), round with `erpRound2()`, compare stock with `erpMore(a, b)`, show quantities / money with `erpMoney()` ("10,000.00", as the server shows them) in table rows and totals; stock boxes get `erpRound2()` values
- A global `input` handler in custom.js keeps every `step="0.01"` box at 2 decimals while typing. It matters because item forms copy the "add" boxes into hidden `quantity[]` / `price[]` fields, which the browser never checks - so the server rule must exist on the hidden array too (`quantity.*`, `debit.*`, `r_quantity.*`, ...), also in controller actions that take a plain `Request`

## 9. Route Conventions
- All routes in `routes/web.php`; group by module using `Route::prefix('module')->group()`
- Named routes are required for all routes; follow `module.action` pattern (e.g., `order.index`, `order.store`)
- Print routes: `/print/{entity}/{id}` pattern, return a Blade view (not a PDF or download)
- API routes: add only if consumed by an external client; keep `api.php` minimal

## 10. Database / Migration Rules
- Always write reversible migrations with both `up()` and `down()`
- Use `unsignedBigInteger` for foreign key columns; declare with `->constrained()` or explicit `foreign()`
- Column names: `snake_case`
- No raw `DB::statement()` in migrations unless unavoidable (e.g., DB views)
- Never modify production data inside a migration — use seeders or Artisan commands

## 11. Coding Standards
- PSR-12 code style throughout
- PHP 8.1+ features are allowed: `match`, named arguments, `readonly`, enums
- Use `Carbon` for all date/time handling — never `date()`, `strtotime()`, or `mktime()`
- Be explicit with column names in queries — never `SELECT *` in complex queries
- No `dd()`, `dump()`, or `var_dump()` in committed code

## 12. Error Handling
- Wrap repository operations that can fail in `try/catch` — catch `\Exception` or specific DB exceptions
- On failure: log the error with `\Log::error()`, flash a user-friendly error message, redirect back
- Do not expose raw exception messages to the user view
- The global exception handler is in `app/Exceptions/Handler.php` — add custom renderers there for new exception types

## 13. Security Rules
- All input must pass through FormRequest `->validated()` — never use `$request->all()` or `$request->input()` directly for mass assignment
- No raw SQL with user input — use Eloquent query builder bindings or `DB::select('...', [$param])`
- File uploads: rules from `App\Support\Uploads` in the FormRequest (`imageRules()` / `productFileRules()`: allowed extensions, content type, size, no SVG, no double extensions), then store with `storeImage()` / `storeFile()` (random name, extension from the file's content, under `public/resources/{folder}`, which `public/resources/.htaccess` keeps from running scripts). Never keep the client's file name or extension
- Enforce permissions at two layers: `$this->middleware(['auth', 'all'])` in the controller constructor (routes carry no middleware, D9) AND the controller Policy check
- Control columns are set by the server, never taken from the form: `stock_type` / `stock_status` / `table_name` (`StockRepository::issuanceHeader()`, `Delivery::STOCK_HEADER`), order status / numbers / creator, line totals (price x quantity), `ledger_flag` / `transfer_pair_id`. Edits use an explicit field list, never `$request->input()`
- Log all create/update/delete operations on critical models via Spatie activity log: a new document / master-data model gets `use Concerns\LogsChanges;` and an entry in `App\Support\ActivitySubjects::MODELS` (lines: `parent` => [document, fk]); a new record page gets an entry in `ActivitySubjects::pages()`

## 14. Frontend / AJAX Rules
- Bootstrap for layout — do not introduce new CSS frameworks
- AJAX via Axios (pre-configured); all JSON responses must follow this shape:
  ```json
  { "success": true|false, "message": "...", "data": {...} }
  ```
- Do not add SPA frameworks (React, Vue, Alpine) without an explicit project-level decision
- Vite handles all asset bundling — do not add separate webpack or rollup configs

## 15. Pagination Rules
- Paginate any query that could return more than 50 records in a listing view
- Use Laravel's `->paginate($perPage)` — default `$perPage = 25` unless the view specifies otherwise
- Pass the paginator to the view and render with `$results->links()` using the Bootstrap preset

## 16. Testing Rules
- Tests run only against the database `smarterp_test` (`.env.testing`, `phpunit.xml`; `tests/TestCase.php` aborts the run otherwise). The whole suite is safe to run: `php artisan test` (docs/TESTING.md)
- Every test uses `DatabaseTransactions`, never `RefreshDatabase` (it would empty `smarterp_test`, whose master data the tests use)
- A bug fix gets a regression test in `tests/Feature/` that fails before the fix
- Do not write unit tests for repository methods that only wrap Eloquent calls

## 17. Artisan Command Rules
- Add Artisan commands in `app/Console/Commands/` only for scheduled tasks, batch jobs, or one-off data operations
- Do not duplicate logic already in repositories inside commands — call the repository from the command
- Register commands in `app/Console/Kernel.php`

## 17b. Integrity Rules (2026-11-25)
- Stock: use the shared formula in `StockItemRepository` (`materialStock()`, `pStock(?array $productTypeIds)`, `productStockAggregate()`, `materialReceiptTotals()` / `productReceiptTotals()`, `returnsPerReceiptLine()`); never join `return_materials` straight to `receive_materials` and SUM both (one receipt line with two returns would count twice)
- Material stock-outs: `lockMaterials($ids)` as the FIRST read of the save's transaction, write the lines, then `assertMaterialsAvailable($ids, [$stockId])` (never negative, D3). Money: `TransactionRepository::lockMoneyAccounts([$bankIds])` first (cash locks the `company` row), then the balance check. Under REPEATABLE READ the snapshot is taken at the first plain SELECT, so the lock must come before it
- Every multi-statement save runs in one `DB::transaction` (orders, purchases, receipts, MProcess, payments + bank charges, transfers)
- Document numbers: `App\Support\DocumentNumbers` inside the save's transaction (MAX + 1 under a lock, Asia/Karachi), never COUNT + 1
- Lock once used (D4): refuse with `DocumentLockedException` (message ends with `ASK_ADMIN`); harmless fields (dates, remarks, descriptions) stay editable
- Order status changes go through `OrderRepository::assertStatusChange()` (`Order::TRANSITIONS`; moving back is `reopen`, admin only)

## 18. Quick-Reference Don'ts
- Don't call Eloquent directly in controllers — always go through a repository
- Don't add middleware without registering it in `app/Http/Kernel.php`
- Don't create new helper files without adding them to `composer.json` `autoload.files`
- Don't use `Session::put()` for flash data — use `->with()` on redirects
- Don't hardcode company name, currency symbol, or logo path — read from `Company` model or config
- A vendor payment is either linked to a purchase (`order_id` = purchase_id) or a General Payment (`order_id` = 0); both post the same ledger/cash entries
- Don't use the ordered qty for stock updates — always use the **approved qty** from the receive record
- Deleting: implement `deletionImpact($id)` (blockers / cascades) + `delete($id)` in the repository and use `deletionCheckResponse()` / `runDeletion()` in the controller; never cascade-delete another document's history, refuse instead (see claude-memory.md "Deletion")
- Every action button in a view goes inside `@can(ability, Model::class)` matching the controller's `authorize()`; every controller action (including store / update / AJAX) authorizes
- Keep a space between Blade directives (`@endcan @endif`); `@endcan@endif` is not compiled
- New permission: add it via migration (grant Admin), list it in `App\Support\PermissionCatalog`, check it in a policy; never check role ids outside AuthServiceProvider's Gate::before
