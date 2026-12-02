CONFIDENTIAL - do not commit or deploy

# SmartERP cleanup report (dead, unused, redundant, stale), 2026-11-26

Advisory only. Nothing in the code base was changed; the only files written are this report and
`docs/AUDIT_QUESTIONS.md`. Branch `surgical-fix` at `86586bf`. Every claim is marked **VERIFIED**
(searched / ran it) or **READ-ONLY** (inferred from reading code). Secrets are never shown.

---

## 1. Summary

- **40 findings** (D-001 to D-040) + 7 duplication items (DUP-1 to DUP-7) + 13 risky leftovers (R-01 to R-13) + 24 documentation-drift items (DD-01 to DD-24) + 5 database items (DB-1 to DB-5, report only).
- **By confidence:** HIGH 18, MEDIUM 15, LOW 3, not rated / keep 4. **By type:** dead or unreachable PHP 19 (D-001-D-019), views / JS / CSS / static assets 11 (D-020-D-030), commented-out code / debug / tests 5 (D-031-D-034, D-040), dependencies / config / CI 5 (D-035-D-039).
- **Removable with HIGH confidence (batches A-E, section 4):** **18 files deleted (~1,040 lines) + ~1,340 lines removed inside ~50 other files**; no route, DB or behaviour change. Expected test impact: none (no test touches these items, VERIFIED by search), except one skeleton test removed in batch E.
- **Removable after owner check (MEDIUM):** about **1,600 files / ~64 MB** of unused theme material (`resources/views/Template/` 898 files 40 MB; 580 unused bundle files 14.3 MB; 34 theme page scripts; 87 demo images ~9.8 MB), the unused Vite/axios pipeline, `print.js`, `public/project.html`, 5 unlinked routes and the Laravel-org GitHub workflows.
- **Top risks:** (1) the repository **is pushed to GitHub** (`origin` has `main` and `surgical-fix`) and git tracks the attendance database `public/resources/att2000.mdb` plus 86 uploaded customer / employee / vendor / product files, on top of the DB dumps in history already listed in OWNER_ACTIONS §3 (R-05, R-06); (2) the **Edit button on delivery returns renders a view that does not exist** (500 error, D-014); (3) `DELETE /company/{id}` deletes the only company row with no deletion check (R-01); (4) `User::ROLE_MANAGER = 2` and CLAUDE.md say id 2 is Manager, but in the data id 2 is "Store Incharge" (D-015, DD-04).
- **Baseline:** 160 tests, **153 pass, 7 fail** (the 7 documented known failures, same causes), 1830 assertions, on `smarterp_test` only. Pint `--test`: 117 of 392 files with style issues. No build or static analysis possible (section 8).
- **Needs your decision:** Q25-Q38 in `docs/AUDIT_QUESTIONS.md` (Template folder, theme assets, Vite, print.js, delivery-return edit, GitHub workflows, uploads in git, repository visibility, five unlinked routes, role constants, missing audit docs).

---

## 2. Method, and what was NOT checked

### 2.1 Method (all read-only)

1. Read CLAUDE.md, claude-rules.md, claude-memory.md, docs/*.md, README.md, Readme.txt, composer.json, package.json, vite.config.js, phpunit.xml, .env.example, .env.testing (values masked), tests/TestCase.php.
2. `git status --short` at start: **empty (clean tree)**.
3. Route table from the framework: `php artisan route:list --json` (437 routes) saved to the scratchpad.
4. A Python cross-reference index (scratchpad, not in the repo) over `app/`, `routes/`, `resources/views/` (excluding `Template/`), `resources/js|css`, `config/`, `database/{seeders,factories,migrations}`, `tests/`, `bootstrap/` and the project's own JS in `public/assets/js/`. It indexes every `->name` / `::name` member access, every single- and double-quoted string (scanned in separate passes so a route name inside `href="{{ route('x') }}"` is found) and every identifier, then reports per symbol: production references, test-only references, self-only references.
5. Every candidate from the index was re-checked by hand with `grep -rnw` over the whole tree including docs, and its code was read. Last change = `git log -1 -L<line>,<line>:<file>` (method) or `git log -1 -- <file>`.
6. Database metadata read with SELECT only from **`smarterp_test`** (the test copy of the development data). `smarterp_erp` was not queried. No page was loaded on any server.
7. Tests: `php artisan test` (guard confirmed first, section 8). Pint: `vendor/bin/pint --test` (check mode, writes nothing).

### 2.2 Indirect-reference mechanisms in this project and how each was searched

| Mechanism | Present? | How searched / result |
|---|---|---|
| Route names as strings (`route('x')`, `redirect()->route`) | yes | quoted-string index; then the URI itself (`'addMaterial'`, `"/ptc/..."`, `appUrl('...')`) in views, app, tests and `public/assets/js/*.js`. VERIFIED |
| Route names built from variables | yes | `grep 'route\(\s*\$\|route\([^)]*\.\s*['"]'` → `route($register['route'].'.add')` etc. in asset/liability views and AssetEntryController (all `asset.*` / `liability.*` routes are live through this), `route($page['route'])`, `route($item->link_route ...)`, `route($viewRoute ...)`, `route($docRoute ...)`. VERIFIED |
| Old URLs → 301 redirects | yes | `routes/web.php:502` loop (`dailyIssue`, `materialDetail`, `pLedger`, `productLedger`, ...): unnamed closures, kept on purpose (claude-memory "Reports menu names"). REPORT ONLY |
| View names (`view()`, `@include`, `@extends`, `@each`, `@component`) | yes | regex over app/views/routes; dynamic names `view($x)`, `view('a'.$b)`, `@include($x)` searched: **none exist**. Missing-on-disk check: 2 found (D-014, D-007). VERIFIED |
| View composers | yes | `AppServiceProvider`: `View::composer('print.*')`, `('index')`. A wildcard composer does not make a view rendered. VERIFIED |
| Controller ↔ route | yes | route:list actions vs every public controller method. VERIFIED |
| Controller middleware `->except()/->only()` method-name strings | yes | found `DeliveryController.php:65-66` naming `getCustomerAddress` (method has no route). VERIFIED |
| Policies and Gate ability names | yes | `AuthServiceProvider::$policies` map; `authorize('contractors_*')` resolves to `VendorPolicy::contractors_*`; `Gate::before` (admin). Policy auto-discovery: `ContractorPolicy` has no `App\Models\Contractor`. VERIFIED |
| Permission names built at runtime | yes | `CategoryPolicy` / `HeadPolicy` use `'categories_'.$action`, `'heads_'.$action`; `PermissionCatalog` builds `{module}_{action}`. All 123 permission rows in `smarterp_test` are reachable. VERIFIED |
| Middleware aliases | yes | `app/Http/Kernel.php` aliases vs controller constructors and routes. VERIFIED |
| Service providers / container bindings | yes | 5 providers; no `bind`/`singleton`/`macro`; `BroadcastServiceProvider` commented out in config/app.php. VERIFIED |
| Events, listeners, observers | yes | `EventServiceProvider`: framework `Registered` listener + `$observers` (StockObserver, StockItemObserver). No app events/listeners. VERIFIED |
| Scheduled tasks / cron | no | `Console\Kernel::schedule()` empty; no crontab or hosting cron file in the repo. Hosting cron **not checked** (no access). |
| Artisan commands (called by people / scripts / docs) | yes | `app/Console/Commands/` auto-loaded (`$this->load`); 5 Backfill commands documented in claude-memory / DATA_FIXES. REPORT ONLY |
| Queued jobs / serialized payloads | no | no `app/Jobs`; `jobs` and `failed_jobs` tables: 0 rows in `smarterp_test`. Live DB not checked. |
| Class names stored in DB rows | yes | `activity_log.subject_type`: `App\Models\PartyPrice`, `App\Models\StockBatch`, `App\Models\User`; `causer_type`: `App\Models\User`. These classes must not be renamed. No morph map. Notifications table: none. VERIFIED (test copy) |
| Reflection / dynamic calls | barely | `grep '\$this->\$\|->{\$\|call_user_func\|method_exists\|[\$this, '"'"'...'"'"']\|new \$'` → only `[$this,'normalizeBadge']`, `->{'leftJoinSub'/'joinSub'}`, `$company->{$key}`, `method_exists($record,'toArray')`. None reaches a candidate. VERIFIED |
| Eloquent accessors / scopes | yes | index also searched `scopeX` → `->x(` and `getXAttribute` → `x`. VERIFIED |
| JS called from HTML (`onclick=`, inline) | yes | function-name search across views + own JS (scratchpad `jsfuncs.py`). VERIFIED |
| Public URLs / external callers / webhooks | partly | No webhook or API client code. Public: `api/user` (Sanctum), `sanctum/csrf-cookie`, `_ignition/*` (dev package), `public/project.html`. External callers **not checkable** from the repo. |
| Documentation telling people to use something | yes | docs/*.md, claude-*.md, README, Readme.txt searched for every candidate name. VERIFIED |
| Hosting / CI | yes | `.github/workflows/*` read (D-037). GitHub Actions run history **not checked** (would need the GitHub API). |

### 2.3 Not checked, and why

- **Unused CSS selectors** in `public/assets/css/style.css` (489 KB), `app.min.css` (225 KB), `components.css` (155 KB): needs a coverage tool against rendered pages (PurgeCSS or browser coverage). None installed; installing is not allowed; loading pages is not allowed. Recommendation in 8.4.
- **Unused local variables / unreachable statements inside methods**: needs PHPStan/Larastan (not installed). Only constant-condition branches were searched (`if (true|false|0|1)`, `&& false`, `|| true`): none.
- **HTTP behaviour** (e.g. that `delivery-return.edit` answers 500): inferred from code (view file absent on disk and in all of git history), not requested over HTTP.
- **Live database `smarterp_erp`, production server, hosting cron, GitHub repository visibility, GitHub Actions history**: no access / not allowed.
- **npm build**: `node_modules` is absent; installing is not allowed. Also moot: no view loads a Vite bundle (D-035).
- **Duplicated tests**: test names were reviewed, no deep semantic comparison of 26 test files.
- **Stock-formula copies**: `return_materials` appears in 13 files; I did not re-verify each against the "one formula" rule (claude-memory says this was consolidated 2026-11-25). Listed as DUP-7.

---

## 3. Candidate table

Columns: ID | type | location | why it looks unused | evidence | callers | last git change | confidence | risk if wrong | action | effort.
"Index" = the cross-reference index of 2.1-4; "grep" = `grep -rnw <name>` over app, routes, resources, tests, config, database, public/assets/js, *.md, docs.

### 3.1 Dead PHP

| ID | Type | Location | Why unused | Evidence | Callers | Last change | Conf. | Risk if wrong | Action | Effort |
|---|---|---|---|---|---|---|---|---|---|---|
| D-001 | empty controllers (10) | `app/Http/Controllers/{HeadType,IGroupItem,OrderItem,ProductType,PurchaseItem,ReceiveMaterial,ReturnMaterial,Role,Salary,StockItem}Controller.php` (394 lines) | `make:controller` stubs: every method body empty; no route points at them | route:list: 0 actions on these classes; class-name grep: 0 hits outside the files except `claude-memory.md:88` (RoleController in a table; roles are served by `AdminController`, `routes/web.php:77-79`); non-trivial-line count per file = 0. VERIFIED | none | 6844603 2025-05-16 "Changes upto ProductPurchase and Role&Permissons" | HIGH | none (no route, no reference) | REMOVE | S |
| D-002 | dead FormRequest | `app/Http/Requests/ReceiveMaterialRequest.php` | declares `class ReceiveMaterialRequest123` (file/class mismatch): not autoloadable; rules say "Not Used" (line 25) | not in `vendor/composer/autoload_classmap.php`; grep `ReceiveMaterialRequest`: only the file. VERIFIED | none | 0676ab5 2024-03-02 "Stock Work" | HIGH | none | REMOVE | S |
| D-003 | dead model file | `app/Models/Attendance.php` | declares `class AttendanceModule` (mismatch), empty "dummy for policy binding"; neither name used; AttendancePolicy is bound elsewhere | classmap: absent; grep `AttendanceModule` and `App\Models\Attendance`: only the file. VERIFIED | none | f31d415 2025-09-20 | HIGH | none | REMOVE (+ fix claude-memory "HR: Attendance") | S |
| D-004 | unregistered policy | `app/Policies/ContractorPolicy.php` | not in `AuthServiceProvider::$policies`; auto-discovery needs `App\Models\Contractor`, which does not exist; contractor checks run through `VendorPolicy::contractors_*` (`VendorController.php:69,97,109,186...`, `ImageController.php:63`) | grep `ContractorPolicy`: only classmap. VERIFIED | none | c93d2d2 2026-11-13 | HIGH | contractor authorization unchanged (VendorPolicy does it) | REMOVE | S |
| D-005 | repository / model methods with no caller (15) | `PackingCartonItem::packingCarton` (Models/PackingCartonItem.php:23-26); `ProductMaterial::isProduct` (:35-38); `AdminRepository::permission` (:22-24); `ImageRepository::delete2` (:50-56); `ProductMaterialRepository::getMaterialComponents` (:151-162), `::storeProductComponent` (:182-188), `::deleteProductComponents` (:236-241); `ProductTypeRepository::updatePro` (:54-61); `ReceiveMaterialRepository::rSumProduct` (:100-127); `StockItemRepository::orderDeliveryTemp` (:517-570), `::gStock` (:711-821), `::orderDeliveryOld` (:967-991); `StockRepository::wagesNotUsed` (:250-332), `::receivingIssue` (:530-540); `DeletionImpact::hasDependents` (Support/DeletionImpact.php:77-80) | names like *Old*, *Temp*, *NotUsed*, *2*; no call | index: 0 member/quoted refs; grep -w each name: 0 other hits (isProduct / permission hits are unrelated variables/words; `grep '->permission(\|::permission(\|->isProduct('` = 0); no dynamic dispatch (2.2). VERIFIED | none | 2025-05-16 (9 of them), 2025-12-17 (5), 2026-11-13 (hasDependents) | HIGH | low: a future caller would get "undefined method" at once | REMOVE | S |
| D-006 | test-only methods | `StockItemRepository::pStockByProductType` (:680-694), `::updateProductStock` (:1112-1147) | no production caller | used only by `tests/Feature/StockFormulaTest.php:111`, `tests/Feature/StockBatchTest.php:139`; pStockByProductType is named in claude-memory:425 as part of the stock-formula API. VERIFIED | only tests | 2025-12-22 / 2025-10-18 | MEDIUM | removing changes 2 tests | KEEP AND DOCUMENT (mark "used by tests") | S |
| D-007 | unrouted controller methods with bodies | `TransactionController::createCashBalance` (:347-358), `::ajaxGetCustomerCurrency` (:595-620), private `::getDebitAccount` (:1431-1438), `::getCreditAccount` (:1443-1462); `VendorController::index` (:46-55, comment "Not Used Gone to Two Separate Pages"); `AuthController::register` (:68-71, renders `view('register')` which does not exist); `DeliveryController::getCustomerAddress` (:864-876, plus the two names in `->except/->only` at :65-66); `Controller::getImage` (protected, :36-39) | no route (route:list) and no internal call | index + grep -w: 0 callers; `register.blade.php` absent (missing-view scan). VERIFIED | none (getCustomerAddress: only the middleware name list) | 2025-05-16 / 2025-11-27 / 2025-12-30 | HIGH | none: unreachable without a route | REMOVE | S |
| D-008 | empty unrouted methods in live controllers (17) | `CategoryController::edit`/`show` (:53-59); `HeadController::show`/`edit` (:87-93); `IGroupController::destroy` (:154-156); `ImageController::index/create/store/show/edit/update` (:19-41; `destroy` is live); `ProductCostController::destroy` (:147-150); `ProductMaterialController::create` (:48-51), `::destroy` (:139-142); `DeliveryController::create` (:105-109); `TransactionController::create` (:260-263), `::edit(Box $id)` (:1022-1025, `Box` class does not exist) | resource-controller leftovers: empty or `authorize()` only; no route | route:list. VERIFIED | none | mostly 2025-05-16 | HIGH | none | REMOVE | S |
| D-009 | live routes with empty actions | `bank.show` GET `/bank/{id}` → `BankController::show` (:101-104, authorize then nothing = blank page); `bank.edit` GET `/editBank/{id}` → `BankController::edit(Box $id)` (:106-109; `App\Http\Controllers\Box` does not exist → resolution error) | not linked anywhere | name index 0; URI search `editBank`, `'bank/'`: 0 in views/JS. VERIFIED (behaviour READ-ONLY) | none | 6844603 2025-05-16 | MEDIUM (public URL) | someone's bookmark gets 404 instead of blank/500 | REMOVE AFTER OWNER CHECK (Q34) | S |
| D-010 | unlinked route | `ajaxPayee` GET `/ajaxPayee` → `TransactionController::ajaxPayee` (:552); comment "Payees for Journal Voucher" | JV forms do not call it | name and URI search: 0 hits in views / JS. VERIFIED | none | 6cf43fe 2025-11-27 | MEDIUM (public URL) | a form I missed calls it by a built URL | REMOVE AFTER OWNER CHECK (Q34) | S |
| D-011 | unlinked route | `ptc.receive.form` GET `/ptc/{id}/receive` → `StockController::ptcReceiveForm` (:2215) | pages link `ptc.receive.issuance` instead (`ptcInfo.blade.php:238`) | name 0; no redirect to it; URI only shared with the POST `ptc.receive.store`. VERIFIED | none | d2032a0 2025-12-08 | MEDIUM | typed / bookmarked URL | REMOVE AFTER OWNER CHECK (Q34) | S |
| D-012 | unlinked route + view | `company.show` GET `/company/{company}` → `CompanyController::show` (:53-59) + `resources/views/companyInfo.blade.php` | `company` redirects to `company.edit`; nothing links show | name 0; `'companyInfo'` only in `show`. VERIFIED | none | 2025-05-16 | MEDIUM | low | REMOVE AFTER OWNER CHECK (Q34) | S |
| D-013 | unlinked destructive route | `company.destroy` DELETE `/company/{company}` → `CompanyController::destroy` (:92-98) | no UI; see R-01 | name 0, URI 0 in views. VERIFIED | none | 2025-05-16 | MEDIUM | none (no UI uses it) | REMOVE AFTER OWNER CHECK (Q33) | S |
| D-014 | broken path (not dead code) | `delivery-return.edit` → `DeliveryReturnController::edit` (:182-196) renders `view('editDeliveryReturn')`; the file does not exist and never existed in git (`git log --all -- resources/views/editDeliveryReturn.blade.php` empty). So `delivery-return.update` (POST `/delivery-return/{id}`, `::update` :198) is unreachable. Edit buttons: `deliveryReturn.blade.php:44`, `deliveryReturnInfo.blade.php:16` | missing view | missing-view scan; name search for `delivery-return.update`: 0. VERIFIED (500 response READ-ONLY) | Edit buttons (broken) | 0396141 2025-09-13 | HIGH that it is broken | users already hit a 500 | UNSURE: build the page or remove Edit (Q26) | M |
| D-015 | unused constants | `User::ROLE_MANAGER = 2` (Models/User.php:25), `User::ROLE_ACCOUNTANT = 3` (:26); `MaterialPriceLog::SOURCE_EDIT` (:12); `PartyPrice::SOURCE_BACKFILL` (:29) | ROLE_*: never used, and wrong: roles in the data are 1 Admin, 2 Store Incharge, 3 Accountant, 4 Export, 5 Director, 6 Manager. SOURCE_*: document stored `source` values | grep -w: 0 hits besides definitions (ROLE_* named in CLAUDE.md and claude-memory). `SELECT id,name FROM roles` on smarterp_test. VERIFIED | none | — | HIGH (ROLE_*), LOW (SOURCE_*) | ROLE_*: none; SOURCE_*: they document DB values | ROLE_*: REMOVE AFTER OWNER CHECK + fix docs (Q35); SOURCE_*: KEEP AND DOCUMENT | S |
| D-016 | unused injections / imports | injected, never used: `DeliveryReturnController::$orderRepository`, `IGroupController::$materialRepository`, `$stockRepository`, `ReportController::$productMaterialRepository`. Unused `use`: `Request` in Admin/Attendance/Company/Head/MProcess/ReceiveController; `DeliveryReturn` in DeliveryReturnController; `Transaction` in PayrollController; `DB` in AttendanceRepository; `Carbon` in StockAdjustmentRepository | | scratchpad `unused_props.py` (property used once = assignment only; checked subclasses). READ-ONLY for imports (an import used only in a docblock would be missed) | none | — | HIGH | none | REMOVE | S |
| D-017 | framework skeleton | `routes/channels.php` (BroadcastServiceProvider commented out in config/app.php:168 so never loaded), `routes/console.php` (`inspire`), empty `Console\Kernel::schedule()` | Laravel defaults | read. VERIFIED | none | 2024-02-16 | LOW | none | KEEP AND DOCUMENT | — |
| D-018 | unused middleware aliases | `auth.basic`, `auth.session`, `cache.headers`, `can`, `guest` (→ `RedirectIfAuthenticated`), `password.confirm`, `precognitive`, `signed`, `verified` | Laravel defaults | grep in controllers/routes: 0 each. VERIFIED | none | — | LOW | none | KEEP AND DOCUMENT | — |
| D-019 | redundant route middleware | `routes/web.php:234` `Route::middleware(['web','auth'])` around one route | `web` is already applied by RouteServiceProvider; D9 says routes carry no middleware (the controller does `auth` for this action) | read. VERIFIED | — | — | HIGH | none | REMOVE the wrapper (keep the route) | S |

### 3.2 Views, JavaScript, CSS, static assets

| ID | Type | Location | Why unused | Evidence | Callers | Last change | Conf. | Risk if wrong | Action | Effort |
|---|---|---|---|---|---|---|---|---|---|---|
| D-020 | dead views (4, 507 lines) | `resources/views/editMProcessOld.blade.php` (215), `headOld.blade.php` (115), `print/order-invoice.blade.php` (110), `print/production-order-invoice.blade.php` (67) | never rendered or included | quoted-name index (dot and slash forms): 0; no dynamic view names exist (2.2); grep `order-invoice\|production-order\|MProcessOld\|headOld` in app/routes/views/js/docs: 0. VERIFIED | none | 2024-10-16; 2026-11-13; 2026-11-11 (print two were restyled in the header rework although unused) | HIGH | none | REMOVE | S |
| D-021 | stray note | `resources/views/Notes.md` (to-do list inside the views folder) | not a view; not rendered | read. VERIFIED | none | 86586bf 2026-11-25 | — | — | KEEP AND DOCUMENT (move to docs/ if wanted) | S |
| D-022 | dead JS block | `resources/views/deliveryInfo.blade.php:326-584`: `printPackingList`, `generateDeliveryInvoiceContent`, `generatePackingListContent`, `printInvoice`, `generateInvoicePrintDocument`, incl. 8 `console.log` (329, 332, 484, 485, 510, 570, 574, 581) | the page now prints through `delivery.commercial` (`printCommercialInvoice`, :656) | no `onclick`/call of `printPackingList` or `generateDeliveryInvoiceContent` anywhere; the others are called only inside this block. VERIFIED | only itself | f7983c7 2026-11-12 (block) | HIGH | none | REMOVE | S |
| D-023 | mostly dead JS file | `public/assets/js/print.js` (523 lines; loaded on every page by `index.blade.php:467`) + `public/assets/css/print.css` (only loaded by print.js) + route `company.data` / `CompanyController::getCompanyData` (used only by print.js and the dead D-022 block) | none of its 10 functions (`printPModal, globalPrint, generatePrintDocument, printPage, printTab, printInvoice, generateInvoiceDocument, openProfessionalPrint, printTableProfessional, disableAutoPrint`) is called from any view or other JS | per-function grep outside print.js: 0 each. But it has a side effect: on `DOMContentLoaded` it runs `disableAutoPrint()`, which strips `window.onload` auto-print scripts on every page. VERIFIED | only itself (+ the side effect) | cb314a4 2026-11-11 | MEDIUM | a page relying on the auto-print stripping would start auto-printing | REMOVE AFTER OWNER CHECK (Q29) | M |
| D-024 | dead JS functions | `public/assets/js/custom.js:1743-1763` `loadAllProducts`; `:3012-3032` `updateAvailableStockOld` | no caller (`loadAllProductsWithStock`, which uses the same route, is live) | function-name search over views + JS. VERIFIED | none | beea179 2025-11-27; d614b10 2024-05-29 | HIGH | none | REMOVE | S |
| D-025 | unused theme page scripts (34) | `public/assets/js/page/`: advance-table, auth-register, calendar, chart-amchart, chart-apexcharts, chart-chartjs, chart-echarts, chart-morris, chat, ckeditor, contact, create-post, editable-table, form-wizard, forms-advanced-forms, gallery1, gmaps-* (8), ion-icons, multiple-upload, owl-carousel, portfolio, posts, sparkline, sweetalert, vector-map, widget-chart, widget-data | theme demo pages; only `index.js`, `datatables.js`, `light-gallery.js`, `toastr.js` are loaded | file-name search in views, app, own CSS/JS. VERIFIED | none | 531e121 2024-02-16 (Initial Commit) | MEDIUM (public static files) | someone links them directly (unlikely) | REMOVE AFTER OWNER CHECK (Q27) | S |
| D-026 | unused theme bundles (24 dirs/files, 580 files, 14.3 MB) | `public/assets/bundles/`: amcharts4, bootstrap-colorpicker, bootstrap-tagsinput, bootstrap-timepicker, chartjs, chocolat, ckeditor, cleave-js, codemirror, dropzonejs, echart, editable-table, flag-icon-css (513 files, 6.4 MB), fullcalendar, gmaps.js, ionicons, jquery-pwstrength, jquery-selectric, jquery-steps, jquery-ui, jquery-validation, jquery.sparkline.min.js, jqvmap, morris, owlcarousel2, prism, upload-preview, weather-icon | not loaded by any view, layout or CSS | `"bundles/<name>"` search in views, app, config and own CSS/JS (incl. app.min.css, app.min.js, scripts.js): 0 each. Used: apexcharts, daterangepicker, bootstrap-social, datatables, izitoast, jquery-3.6.0, lightgallery, material-icons, pretty-checkbox, select2, summernote, sweetalert. VERIFIED | none | 531e121 2024-02-16 | MEDIUM (public static) | a bundle loaded by a URL built at runtime | REMOVE AFTER OWNER CHECK (Q27) | S |
| D-027 | unused images (87 files, ~9.8 MB) | `public/assets/img/{blog(15),posts(9),products(5),users(10),banner(4),image-gallery(20)+thumb(20)}`, `img/image-64.png`, `img/user.png`, `assets/logos/exported.png` (837 KB), `assets/print-logo-old.png` (739 KB) | theme demo / superseded logos | path search (`img/banner`, `image-gallery`, ...) in views, app, CSS, JS: 0. (`banner/2.png` matched only as a substring of `print-logo2.png`.) VERIFIED | none | 2024-02-16; exported 2026-06-19; old logo 2026-11-12 | MEDIUM | a company logo path saved in the DB points at one (checked code only) | REMOVE AFTER OWNER CHECK (Q27) | S |
| D-028 | unused theme copy (898 files, 40 MB) | `resources/views/Template/` = 87 theme demo `.html` pages + an older copy of `public/assets` (differs in custom.css, style.css, custom.js, page/*.js; lacks print.js etc.) | not under `public/`, so never served; no Blade file inside; nothing reads it | grep `Template` in app, routes, config, vite.config.js, bootstrap, resources/js|css, public/index.php, .htaccess: 0; `@extends` targets are only `index`, `print.layout`, `print.layout-voucher`. VERIFIED | none | 531e121 2024-02-16 | MEDIUM (docs tell people "do not modify") | none at runtime | REMOVE AFTER OWNER CHECK (Q25) | S |
| D-029 | stale public page | `public/project.html` (32 KB) "Laravel Order Management System - Project Documentation", links to `http://127.0.0.1:8000/...` | not linked; describes an older system | grep `project.html`: 0. No secrets inside (checked, masked read). VERIFIED | none | 8dcfd9a 2026-03-04 | MEDIUM (public URL) | someone shares the URL | REMOVE AFTER OWNER CHECK (Q37) | S |
| D-030 | unused CSS selectors | theme CSS | — | **not checked** (2.3) | — | — | — | — | UNSURE | — |

### 3.3 Commented-out code, debug leftovers, tests

| ID | Type | Location | Why | Evidence | Last change | Conf. | Action | Effort |
|---|---|---|---|---|---|---|---|---|
| D-031 | commented-out markup in views (32 blocks, ~400 lines) | `addGIssue:109`(10), `addIMM:60`(5), `addIssue:188`(20), `addOrder:97`(9), `addPackingList:60`(8), `addPayOrder:40`(11), `addPayVendor:70`(10), `addReceiveIssue:88`(10), `addVendor:141`(10), `deliveryInfo:73`(10), `deliveryInfo:159`(6), `editIGroup:47`(25), `editIMM:60`(5), `editIssue:193`(20), `editPackingList:59`(8), `editPayOrder:40`(11), `editPayVendor:70`(11), `editVendor:151`(10), `index:340`(91, theme "settingSidebar"), `order:38`(7), `orderInfo:73`(3), `orderInfo:95`(8), `orderStatus:126`(3, HTML comment), `orderStatus:150`(9, HTML comment), `productInfo:354`(10), `ptc:66`(3), `receive:41`(15), `return:66`(33, demo modal), `return:99`(7, script), `user:163`(3), `vendor:37`(3), `vendorInfo:32`(7) (all under `resources/views/`) | `{{-- --}}` / `<!-- -->` blocks containing markup or Blade, never compiled | scratchpad `comments.py` (blocks ≥ 3 lines with `<tag`, `@directive`, `$var` or `route(`); documentation headers at line 1 of partials excluded. **Excluded on purpose:** `print/ptc.blade.php:168` (128 lines, labelled "hidden for now (2026-11-12)"). VERIFIED | various | HIGH | REMOVE (Q36 for any to keep) | M |
| D-032 | commented-out PHP / JS (19 runs, ~80 lines) + debug | `AuthController.php:107-115`; `OrderRequest.php:40-42`; `CustomerRepository.php:41-44`; `EmployeeRepository.php:77-80`; `ProductCostRepository.php:40-54, 77-82`; `TransactionRepository.php:535-540`; `addPayContractor.blade.php:128-148`; `editPayContractor.blade.php:118-138`; `custom.js:3096-3099`; `TransactionController.php:536` (`// error_log(...)`) | dead comments | `comments.py` + debug grep (`dd|dump|var_dump|print_r|ray|error_log|console.log|debugger`): no live `dd/dump/var_dump`; live `console.log` only in D-022. **Excluded:** `config/auth.php:68`, `config/mail.php:55` (framework config examples). VERIFIED | various | HIGH | REMOVE | S |
| D-033 | TODO markers | `orderInfo.blade.php:359` (only one, a format note, not a stub) | — | grep TODO/FIXME/XXX/HACK. VERIFIED | — | — | KEEP | — |
| D-034 | test that asserts nothing | `tests/Unit/ExampleTest.php` (`assertTrue(true)`) | skeleton | read. `tests/Feature/ExampleTest.php` (GET `/` = 200, login page) is a real smoke check but lacks `DatabaseTransactions` (rule 16; it writes nothing). VERIFIED | 2024-02-16 | HIGH | REMOVE Unit one; KEEP Feature one | S |
| D-040 | skipped tests | 10 `markTestSkipped` calls (ClientControlledFieldsTest ×3, DateFormattingTest, MaterialStockOutTest ×3, NumberingTest, OrderIntegrityTest, PayrollTest) | all data-dependent with a reason; none skipped in the baseline run | grep. VERIFIED | — | — | KEEP | — |

### 3.4 Dependencies, config, CI

| ID | Type | Location | Why | Evidence | Conf. | Risk | Action | Effort |
|---|---|---|---|---|---|---|---|---|
| D-035 | unused build pipeline | `vite.config.js`, `package.json` (vite, laravel-vite-plugin, axios), `resources/js/app.js`, `resources/js/bootstrap.js` (skeleton, Echo commented), `resources/css/app.css` (0 bytes) | no Blade file uses `@vite`/`mix()`; no view uses axios (`grep axios` in views and own JS: 0); pages load jQuery / theme JS from `public/assets` | grep. VERIFIED | MEDIUM (claude-rules §14 prescribes Vite + axios) | none at runtime | REMOVE AFTER OWNER CHECK + fix rules (Q28) | S |
| D-036 | composer packages | `guzzlehttp/guzzle` (require): no `GuzzleHttp`/`Http::` use in app/config/routes; `laravel/sail` (require-dev): no docker-compose; `laravel/sanctum`: only `HasApiTokens` + `routes/api.php` `api/user`, `personal_access_tokens` 0 rows | | grep; DB count on smarterp_test. VERIFIED | guzzle / sail MEDIUM; sanctum REPORT ONLY (public API route) | guzzle: Laravel's HTTP client needs it if anyone adds `Http::` later | REMOVE AFTER OWNER CHECK (guzzle, sail); REPORT ONLY (sanctum). Removing = `composer remove`, not done here | S |
| D-037 | foreign CI workflows | `.github/workflows/issues.yml`, `pull-requests.yml`, `update-changelog.yml` (call `laravel/.github` reusable workflows for the Laravel framework repo), `tests.yml` (PHP 8.1-8.3, sqlite extensions, `cp .env.example .env`, push on `master`/`*.x` + every PR + nightly cron) | copied with the skeleton; `tests.yml` cannot pass here (phpunit.xml forces MySQL `smarterp_test`, TestCase aborts otherwise) | read. Run history **not checked**. VERIFIED (content) | MEDIUM (external system) | a nightly failing job on GitHub | REMOVE AFTER OWNER CHECK (Q30) | S |
| D-038 | env / config keys | local `.env` (untracked) sets Laravel-11 names this Laravel 10 config never reads: `APP_TIMEZONE, APP_LOCALE, APP_FALLBACK_LOCALE, APP_FAKER_LOCALE, APP_MAINTENANCE_DRIVER, PHP_CLI_SERVER_WORKERS, LOG_STACK, SESSION_ENCRYPT, SESSION_PATH, BROADCAST_CONNECTION, CACHE_STORE` → cache falls back to `file` (config/cache.php:18 reads `CACHE_DRIVER`), timezone is the hard-coded `'UTC'` (config/app.php:73). `ALLOW_DATA_RESET` still in `.env.testing:25` and as the last comment of `.env.example` (switch removed 2026-11-25). `.env.example` lacks `ATTENDANCE_DB_PATH`, `ATTENDANCE_DB_ALLOWED_DIRS` (read by config/attendance.php) | | key names compared with every `env('…')` in config/app/routes/database (values not read). VERIFIED | HIGH | none | KEEP AND DOCUMENT; tidy `.env.example`/`.env.testing` lines | S |
| D-039 | skeleton metadata | `composer.json` name `laravel/laravel` + skeleton description; `.styleci.yml` (StyleCI not referenced anywhere; Pint is the documented tool); README badges point to `yourusername/SmartERP` and a `LICENSE` file that does not exist | | read; `ls LICENSE*`: none. VERIFIED | LOW | none | KEEP AND DOCUMENT | S |

### 3.5 Database (REPORT ONLY, never removal candidates)

| ID | Item | Evidence (smarterp_test, SELECT only) |
|---|---|---|
| DB-1 | tables `work_times`, `work_holidays`: their own columns (`work_time_id, time_from, time_to, date_from, date_to, grace_time`, `work_holiday_id, date_from, date_to`) appear nowhere in code; claude-memory says unused since 2026-11-21 | column-name index vs `information_schema.columns`. VERIFIED |
| DB-2 | `personal_access_tokens` (Sanctum, 0 rows), `cache_locks` (cache driver is `file`, see D-038): no code reference | VERIFIED |
| DB-3 | `permissions`: 123 rows, all reachable (incl. `categories_*`, `heads_*` built at runtime). claude-memory says 114. `roles`: 6 (see D-015). `activity_log` stores `App\Models\{User,PartyPrice,StockBatch}` (do not rename those classes) | VERIFIED |
| DB-4 | migrations (73), seeders (`DatabaseSeeder`, `PermissionRoleSeeder`, `StocksTableSeeder`), `database/schema/mysql-schema.sql`, `App\Support\UniqueIndexGuard` (used only by migrations 2026_11_25_100001-4) | KEEP |
| DB-5 | Artisan commands `stock:backfill-batches`, `ptc:backfill-start-stage`, `ptc:backfill-virtual-stock`, `stock:backfill-rejected-stage`, `prices:backfill`: no code caller (by design), documented for the owner | REPORT ONLY |

---

## 4. Proposed removal batches

Each batch is one small commit. After each: `php artisan test` must still give **153 passed, 7 failed** (the same 7), plus the extra checks listed. Run `php artisan route:list` before and after where routes change.

### Batch A - dead PHP classes (HIGH)
Files to delete: the 10 stub controllers of D-001; `app/Http/Requests/ReceiveMaterialRequest.php` (D-002); `app/Models/Attendance.php` (D-003); `app/Policies/ContractorPolicy.php` (D-004). **13 files, ~520 lines.** Then `composer dump-autoload` (regenerates vendor/composer only). Also fix DD-09 / DD-10 in claude-memory.md in the same commit.
Test impact: none (no test references them). Verify: `php artisan route:list` unchanged (437); `php artisan test`; `grep -rn "RoleController\|AttendanceModule\|ContractorPolicy" app routes` = 0.

### Batch B - dead methods (HIGH)
The 15 methods of D-005, the methods of D-007 (incl. the two names in `DeliveryController.php:65-66`), the 17 empty methods of D-008, the `['web','auth']` wrapper of D-019 (keep its route), unused injections/imports of D-016. **~560 lines inside ~22 files.**
Test impact: none. Verify: `php artisan route:list` → same 437 routes with the same actions; `php -l` on each changed file; full suite; open (on a dev copy) Deliveries create/edit and a JV form.

### Batch C - dead views (HIGH)
Delete the 4 views of D-020. **4 files, 507 lines.** Verify: `php artisan view:cache` succeeds (compiles every view; then `view:clear`); full suite (`PageSmokeTest`, `RoleLinkCrawlTest` render real pages).

### Batch D - dead JavaScript (HIGH)
`deliveryInfo.blade.php:326-584` (D-022, ~258 lines incl. the 8 console.log), `custom.js` `loadAllProducts` and `updateAvailableStockOld` (D-024, ~42 lines). Verify: open a delivery page on a dev copy, use "Print Commercial Invoice" and "Export to Excel"; open an issuance form with product lines (uses `loadAllProductsWithStock`); browser console shows no ReferenceError.

### Batch E - commented-out code and the skeleton unit test (HIGH)
D-031 (32 view blocks, ~400 lines; except any you list under Q36 and the dated block in `print/ptc.blade.php:168`), D-032 (~80 lines), `tests/Unit/ExampleTest.php` (D-034). Verify: `php artisan view:cache`; full suite → **152 passed, 7 failed** (one fewer test because the unit example is gone; 159 tests).

### Needs owner check (MEDIUM) - with the exact question
| Item | Question (Q-number in AUDIT_QUESTIONS.md) |
|---|---|
| D-028 `resources/views/Template/` (898 files, 40 MB) | Q25: delete the purchased theme's demo copy from the repository (keep the original zip outside git)? |
| D-014 delivery-return Edit (500) | Q26: build the missing edit page, or remove the Edit buttons + `edit`/`update` routes (delete and re-enter, like stock adjustments)? |
| D-025, D-026, D-027 theme scripts, bundles, demo images (~650 files, ~24 MB) | Q27: delete them? |
| D-035 Vite / axios / package.json | Q28: drop the unused Vite pipeline and change claude-rules §14, or keep it for future use? |
| D-023 print.js + print.css + `company.data` | Q29: remove; does any page still need the auto-print stripping? |
| D-037 GitHub workflows | Q30: delete the 3 Laravel-org workflows; delete or rewrite `tests.yml`? |
| D-009, D-010, D-011, D-012 unlinked routes (`bank.show`, `bank.edit`, `ajaxPayee`, `ptc.receive.form`, `company.show` + `companyInfo` view) | Q34 |
| D-013 `company.destroy` | Q33 |
| D-015 `ROLE_MANAGER/ROLE_ACCOUNTANT` | Q35 |
| D-029 `public/project.html` | Q37 |
| D-036 guzzle, sail | Q28 (same decision family: unused packages) |

---

## 5. Duplicated logic

| ID | What | Places | Source of truth | How to merge safely |
|---|---|---|---|---|
| DUP-1 | Print-layout JS helpers, **byte-identical** | `applyChromeHeights`, `cellsByColumn`, `alignPrintTables`, `widenLongMetaFields` in `print/layout.blade.php:748-830` and `print/layout-voucher.blade.php:558-640` (~8 KB each copy) | either (identical) | move to `print/partials/layout-scripts.blade.php`, `@include` from both layouts; verify by printing one A4 document and one voucher before/after (same output) |
| DUP-2 | Document / reference numbering | `App\Support\DocumentNumbers` (MAX + 1 under lock) vs COUNT + 1 with an exists-probe loop: `StockRepository::issueRefNo` (:455), `::receiveRefNo` (:477), `PtcStockRepository::releaseRefNo` (:1339), and COUNT + 1 **without** probe: `DeliveryReturnController::generateReturnNo` (:315, `DR-{ym}-{n}` counted per delivery, so two deliveries in one month can both get `DR-2611-001`) and `StockBatchRepository:231` (split suffix) | `DocumentNumbers` (CLAUDE.md: "Never COUNT + 1") | add `nextPtcIssueNo / nextPtcReceiptNo / nextReleaseNo / nextDeliveryReturnNo` to DocumentNumbers, switch callers inside their existing transactions, keep formats; add NumberingTest cases. Not a removal: a behaviour change, schedule separately |
| DUP-3 | `printInvoice` defined twice | `print.js:306` and `deliveryInfo.blade.php:483` (the page copy shadows the global one) | neither is called (D-022, D-023) | disappears with batches D and Q29 |
| DUP-4 | Same form JS copied between add and edit pages | `createCity` ×6 (add/edit Contractor, Employee, Vendor), `createSize`, `getProductOptions`, `updateOpeningStockOptions`, `updateSelectionOrder` (add/editProduct), `updateRemoveButtons` (add/editEmployee), `updateAmountLabel` (add/editGeneralVoucher), `updateDisplay` (add/editPayVendor), `toggle` (add/editPayEmployee), `updateComponentSerialNumbers` (addPTC, ptcIssuance), `updateFormAction` ×4 | none designated | low priority; move each pair into `custom.js` (already loaded everywhere) one module at a time; compare the copies first (not diffed here) |
| DUP-5 | Money formatting | 481 `number_format(` calls in app + views vs the rule "Format all monetary values via NumberHelper" | `App\Helpers\NumberHelper` | do not mass-replace; NumberHelper output may differ (separators / decimals). Document the rule as aspirational or migrate per screen with a print comparison |
| DUP-6 | Verified **not** duplicates | `generateVoucherNumber()` (helpers.php) delegates to `NumberHelper`; `Order::generateOrderNo`, `Delivery::generateDeliveryNo` delegate to `DocumentNumbers` | — | nothing to do |
| DUP-7 | Stock formula | `return_materials` appears in 13 files (MaterialRepository 15×, ReturnMaterialRepository 18×, ReturnRepository 15×, TransactionRepository 14×, ...) | `StockItemRepository` builders (claude-rules 17b) | **not checked** whether any of these re-implements stock totals (vs. listing returns). Recommend a focused review of MaterialRepository and TransactionRepository |

---

## 6. Documentation drift

| ID | Document | Says | Reality (evidence) |
|---|---|---|---|
| DD-01 | docs/OWNER_ACTIONS.md:14,57; docs/STABILISATION_2026-11-25.md:3; claude-memory.md:421,435 | links to `docs/AUDIT_QUESTIONS.md` (Q17, Q19-Q24) and `docs/AUDIT_2026-11-25.md` | neither file exists on disk or anywhere in git history (`git log --all -- <path>` empty). `docs/AUDIT_QUESTIONS.md` is created by this audit with Q25+ |
| DD-02 | CLAUDE.md "Key Structural Facts" | `resources/views/Template/` contains static vendor assets; do not modify | it holds theme demo HTML + an outdated asset copy; nothing uses it; real assets are `public/assets` (D-028) |
| DD-03 | claude-rules §6; CLAUDE.md "View Naming" | "Always extend a `Template/` layout"; e.g. `@extends('layouts.app')` | there is no Blade file in Template/ and no `layouts/app`; views extend `index`, `print.layout`, `print.layout-voucher` |
| DD-04 | CLAUDE.md RBAC; claude-memory "User Roles" | three hardcoded roles: 1 Admin, 2 Manager, 3 Accountant | 6 DB roles: 1 Admin, 2 Store Incharge, 3 Accountant, 4 Export, 5 Director, 6 Manager; `ROLE_MANAGER`/`ROLE_ACCOUNTANT` unused; only admin is special (`Gate::before`) |
| DD-05 | claude-rules §14 | "Vite handles all asset bundling"; "AJAX via Axios (pre-configured)"; JSON shape `{success,message,data}` | Vite / axios unused (D-035); AJAX is jQuery / fetch; e.g. `getAllProducts` returns `{data}` only |
| DD-06 | CLAUDE.md stack; claude-memory "Frontend" | ApexCharts / AmCharts; CKEditor | amcharts4 and ckeditor bundles are not loaded (D-026); summernote is the editor |
| DD-07 | claude-memory "Drivers" | Cache = DB | effective cache driver is `file` (D-038) |
| DD-08 | claude-memory "Dev Environment" | Timezone UTC | correct, but the local `.env` sets `APP_TIMEZONE`, which Laravel 10 ignores (D-038) |
| DD-09 | claude-memory "Core Modules" | Config module includes `RoleController` | empty stub; roles live in `AdminController` (D-001) |
| DD-10 | claude-memory "Key Models" | HR: `Attendance` | the file defines an unloadable `AttendanceModule` (D-003) |
| DD-11 | claude-memory "Core Modules" | Orders: "Job numbers (SLE-O001-25 format)" | SLE-O is the **order** number; job no is `{customer_no}/J{YY}-{NNN}` (same file, Order Flow) |
| DD-12 | claude-memory "Attendance machine" (line 390) | "A department without hours falls back to Payroll > Work Hours" | the Work Hours pages were removed 2026-11-21 (same file, line 280) |
| DD-13 | claude-memory "Purchase Ledger by item" (line 417) | Reports > Purchase Ledger = `/pLedger` | renamed to "Purchase Price History", `/reports/purchase-prices` (same file, table at line 405); `/pLedger` is a 301 |
| DD-14 | claude-memory "Permissions" | 114 permissions | 123 rows in `smarterp_test` (live DB not checked) |
| DD-15 | claude-memory "Print System" | 28 dedicated print routes | 43 route URIs contain "print" (some are exports / filters; count method differs, LOW) |
| DD-16 | claude-rules §11, §8, §3 | Carbon only, never `date()`/`strtotime()`; money via NumberHelper; controllers < 200 lines | 100 `date(`/`strtotime(` calls; 481 `number_format(`; 18 controllers over 200 lines (StockController 2730, TransactionController 1670) |
| DD-17 | CLAUDE.md "Critical Business Rules" | "Never COUNT + 1" | 5 COUNT + 1 generators remain (DUP-2) |
| DD-18 | CLAUDE.md D9; claude-rules §13 | routes carry no middleware | one group does (`routes/web.php:234`, D-019) |
| DD-19 | `.env.example` last line; `.env.testing:25` | `ALLOW_DATA_RESET` switch | removed 2026-11-25 (docs/OWNER_ACTIONS §4) |
| DD-20 | `DataResetController.php:11`, `DataResetRequest.php:8`, `SettingsPolicy.php:35` | "TEMPORARY one-time cleanup" | permanent admin tool since 2026-11-25 (owner decision) |
| DD-21 | Readme.txt (2025-05) | MDB path `resources/att2000.mdb`, `URL::asset('resources/att2000.mdb')` | file is `public/resources/att2000.mdb`; downloading it over HTTP is now denied by `.htaccess` |
| DD-22 | README.md | badges / issues for `yourusername/SmartERP`, MIT `LICENSE` link | placeholder account; no LICENSE file |
| DD-23 | AUDIT_REPORT.txt, IMPLEMENTATION_REPORT.txt (June 2026); BATCH_STOCK_UPDATE.md (Oct 2026) | "~42 controllers, ~200 routes" etc. | historical snapshots, superseded by the Nov 2026 docs; nothing links them except memory notes. KEEP (history) but consider a `docs/history/` folder |
| DD-24 | `resources/views/Notes.md` | to-do list | not a view; lives in the views folder (D-021) |

---

## 7. Risky leftovers

| ID | Severity | Item | Evidence | Recommendation |
|---|---|---|---|---|
| R-01 | Medium | `DELETE /company/{company}` (`CompanyController::destroy`) deletes the single company row (logo, contacts, invoice settings used by every print) with no `deletionImpact` check, contrary to the deletion rule; reachable by any role with `settings_delete` | `CompanyController.php:92-98`, `CompanyRepository::delete` (:40-46); no UI. READ-ONLY | remove route + method (Q33) |
| R-02 | Medium | Edit on a delivery return answers 500 (missing view) | D-014 | Q26 |
| R-03 | Low | `/editBank/{id}` type-hints a non-existent class `Box` (error page; with `APP_DEBUG=true` the debug page shows code and settings); `/bank/{id}` blank | D-009 | remove (Q34) |
| R-04 | Medium | Settings > Reset Test Data (deletes all transactional data) is reachable by the Admin role in production | owner decision 2026-11-25 (OWNER_ACTIONS §4) | REPORT ONLY; keep the backup step |
| R-05 | High (if the GitHub repo is or was public), else Medium | git tracks and has pushed `public/resources/att2000.mdb` (attendance data) and 86 uploaded files (customer 7, employee 13, vendor 21, product 33, material 9, box 3) | `git ls-files public/resources`; `git branch -a` shows `origin/main`, `origin/surgical-fix` on github.com | stop tracking new uploads (gitignore `public/resources/*` except `.htaccess`); history removal is an owner decision together with Q17 (Q31, Q32). Never delete the files themselves |
| R-06 | High (if public) | DB dumps in git history (OWNER_ACTIONS §3, Q17 "was the repository ever shared?"): **yes, it was pushed to GitHub** (`origin`) | `git remote -v`, `git branch -a`. Visibility not checked | answer Q17/Q32; follow OWNER_ACTIONS §3 (password changes) |
| R-07 | Medium | `spatie/laravel-ignition` registers `_ignition/execute-solution`, `_ignition/update-config` when dev packages are installed and debug is on | route:list | production: `composer install --no-dev` and `APP_DEBUG=false` (OWNER_ACTIONS §2) |
| R-08 | Low | `.env.testing` is committed and contains an `APP_KEY` ([MASKED]) | `.env.testing:6` | fine for tests; make sure production never reuses it (OWNER_ACTIONS §2 asks for a new key) |
| R-09 | Low | `api/user` (Sanctum) returns the authenticated user as JSON; no tokens exist | `routes/api.php`; `personal_access_tokens` 0 rows (test copy) | REPORT ONLY |
| R-10 | Low | `public/project.html` publicly served description of the system (no secrets) | D-029 | Q37 |
| R-11 | Low | `User::ROLE_MANAGER = 2` points at "Store Incharge" | D-015 | Q35 |
| R-12 | Info | throw-away test passwords inside tests ([MASKED]; users created inside rolled-back transactions); `UserFactory` default password | `tests/Feature/RolePermissionScenariosTest.php:233`, `SecurityBasicsTest.php:25`, `database/factories/UserFactory.php:30` | none |
| R-13 | Info | No hard-coded production credential, API key or token found in tracked files (searched key/password/secret/token patterns, Hash::make literals, mail addresses; `docs/BACKUP.md:49` is a placeholder) | masked grep over `git ls-files` (excluding vendor bundles, uploads, composer.lock) | none |

---

## 8. Baseline test and build results

### 8.1 Test suite
- Guard confirmed before running: `phpunit.xml` forces `DB_DATABASE=smarterp_test`; `.env.testing` points at `smarterp_test`; `tests/TestCase.php` aborts unless both the configured and the connected database are `smarterp_test`. MySQL (MariaDB 10.4.32) was already running; nothing was started.
- Command: `php artisan test` (PHP 8.2.12), 462.6 s.
- **Result: 160 tests, 153 passed, 7 failed, 1830 assertions, 0 skipped.** Exit code 2.
- The 7 failures are exactly the known ones in docs/TESTING.md, with the documented causes:
  - AttendanceMachineTest ×2: no punches for user 24 in March 2024 (`actual size 0 matches expected size 8`).
  - BankChargesTransactionTest ×3: `Field 'role_id' doesn't have a default value` (UserFactory).
  - PayrollTest ×1: department has no Work In / Work Out times.
  - RoleLinkCrawlTest ×1: Edit links on purchases answer 403 for Accountant / Director / Manager (`/editPurchase/84`, `/editProductPurchase/80`, ...).
- **Baseline the removal pass must keep: 153 passed / 7 failed** (152 / 7 after batch E removes the skeleton unit test).

### 8.2 Lint
`vendor/bin/pint --test` (check only): **FAIL, 392 files, 117 with style issues** (app 99, migrations 14, routes/web.php, seeders 1, tests 7; mostly `line_ending`, `single_quote`, `unary_operator_spaces`, `not_operator_with_successor_space`). Nothing was fixed. Recommendation: run Pint in a separate formatting-only commit, never mixed with removals.

### 8.3 Build
Not run: `node_modules` absent and installing is not allowed. Also not needed by the app: no view loads a Vite bundle (D-035).

### 8.4 Static analysis
Installed tools (`vendor/bin`): `phpunit`, `pint` only. No PHPStan/Larastan/Psalm/Rector/PHPMD.
Recommended (not installed):
- **Larastan** (PHPStan for Laravel, dev only): finds unused private methods/properties, unreachable code, calls to missing methods/classes (it would have caught `Box`, `ReceiveMaterialRequest123`, the missing views with its Blade extension off). Risk: a dev dependency with its own Laravel-version constraints; run at level 0-2 first, baseline file for existing errors.
- **PurgeCSS** or browser coverage for D-030 (CSS): needs rendered pages, so on a dev copy with test data only.
- Neither changes production code or the deployed vendor folder if installed as `--dev`.

### 8.5 Git status
- Start: empty (clean tree).
- End: only `docs/CLEANUP_REPORT_2026-11-26.md` and `docs/AUDIT_QUESTIONS.md` new (both untracked, not committed).
