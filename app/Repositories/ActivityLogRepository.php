<?php

namespace App\Repositories;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Support\ActivitySubjects;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Activity Log (Settings > Activity Log, and the history block under record pages).
 * Reads activity_log only; entries are written by Spatie (Models\Concerns\LogsChanges,
 * HandlesDeletion, login / logout). Times are shown in Asia/Karachi (stored in UTC).
 */
class ActivityLogRepository implements GlobalInterface
{
    public const TIMEZONE = 'Asia/Karachi';

    public const PER_PAGE = 50;

    public const EVENTS = [
        'created' => 'Created',
        'updated' => 'Updated',
        'deleted' => 'Deleted',
        'login' => 'Logged in',
        'logout' => 'Logged out',
    ];

    /**
     * Columns shown as a name instead of an id: column => [table, key, label column(s)].
     * Head ids (stages, sizes, units, departments...) all point to heads.
     */
    private const LOOKUPS = [
        'created_by' => ['users', 'id', 'name'],
        'user_id' => ['users', 'id', 'name'],
        'role_id' => ['roles', 'id', 'name'],
        'customer_id' => ['customers', 'customer_id', 'customer'],
        'vendor_id' => ['vendors', 'vendor_id', 'name'],
        'employee_id' => ['employees', 'employee_id', 'name'],
        'material_id' => ['materials', 'material_id', 'name'],
        'product_id' => ['products', 'product_id', 'name'],
        'purchase_id' => ['purchases', 'purchase_id', 'purchase_no'],
        'delivery_id' => ['deliveries', 'delivery_id', 'delivery_no'],
        'receive_id' => ['receives', 'receive_id', 'receive_no'],
        'category_id' => ['categories', 'category_id', 'name'],
        'bank_id' => ['banks', 'bank_id', 'account_title'],
        'payee_bank_id' => ['banks', 'bank_id', 'account_title'],
        'product_type_id' => ['product_types', 'product_type_id', 'product_type'],
        'component_product_type_id' => ['product_types', 'product_type_id', 'product_type'],
        'stage_id' => ['heads', 'head_id', 'name'],
        'product_stage_id' => ['heads', 'head_id', 'name'],
        'current_stage_id' => ['heads', 'head_id', 'name'],
        'next_stage_id' => ['heads', 'head_id', 'name'],
        'start_stage_id' => ['heads', 'head_id', 'name'],
        'end_stage_id' => ['heads', 'head_id', 'name'],
        'issue_for' => ['heads', 'head_id', 'name'],
        'r_stage_id' => ['heads', 'head_id', 'name'],
        'rejected_stage_id' => ['heads', 'head_id', 'name'],
        'size_id' => ['heads', 'head_id', 'name'],
        'color_id' => ['heads', 'head_id', 'name'],
        'unit_id' => ['heads', 'head_id', 'name'],
        'head_id' => ['heads', 'head_id', 'name'],
        'head_type_id' => ['head_types', 'head_type_id', 'name'],
        'expense_head_id' => ['heads', 'head_id', 'name'],
        'department_id' => ['heads', 'head_id', 'name'],
        'machine_type_id' => ['heads', 'head_id', 'name'],
        'material_type_id' => ['heads', 'head_id', 'name'],
        'employee_type_id' => ['heads', 'head_id', 'name'],
        'city_id' => ['heads', 'head_id', 'name'],
        'country_id' => ['heads', 'head_id', 'name'],
        'currency_id' => ['heads', 'head_id', 'name'],
    ];

    /** order_id means the purchase on these (vendor payments) or is not an order at all. */
    private const ORDER_ID_IS_ORDER = [
        \App\Models\Purchase::class, \App\Models\Stock::class, \App\Models\StockAdjustment::class,
        \App\Models\IGroup::class, \App\Models\StockBatch::class, \App\Models\StockItem::class, \App\Models\PackingList::class,
    ];

    /** Customer columns hidden from users who may not see customer names (Gate customer-names). */
    private const CUSTOMER_PRIVATE = ['fname', 'lname', 'email', 'phone', 'fax', 'address'];

    // ------------------------------------------------------------------ GlobalInterface

    public function all()
    {
        return ActivityLog::latest('id')->limit(self::PER_PAGE)->get();
    }

    public function get($id)
    {
        return ActivityLog::findOrFail($id);
    }

    /** The log is written by the application only, never through this repository. */
    public function store(array $data)
    {
        throw new \LogicException('The activity log is read only.');
    }

    public function update($id, array $data)
    {
        throw new \LogicException('The activity log is read only.');
    }

    public function delete($id)
    {
        throw new \LogicException('The activity log is read only.');
    }

    // ------------------------------------------------------------------ Log page

    /**
     * Entries matching the filters, newest first, 50 a page, each prepared for display (present()).
     * Filters: user_id, module, event, dfrom / dto (Y-m-d, local dates), q (text), record ("Order:12",
     * the record and its lines).
     */
    public function search(array $filters): LengthAwarePaginator
    {
        $query = ActivityLog::query()->select('activity_log.*');

        if (! empty($filters['user_id'])) {
            $query->where('causer_type', User::class)->where('causer_id', $filters['user_id']);
        }
        if (! empty($filters['module'])) {
            $module = $filters['module'];
            $classes = ActivitySubjects::classesOf($module);
            $query->where(function (Builder $q) use ($module, $classes) {
                $q->where('log_name', $module);
                if ($classes) {
                    $q->orWhereIn('subject_type', $classes);
                }
            });
        }
        if (! empty($filters['event'])) {
            $query->where('event', $filters['event']);
        }
        if (! empty($filters['dfrom'])) {
            $query->where('created_at', '>=', $this->utcStartOf($filters['dfrom']));
        }
        if (! empty($filters['dto'])) {
            $query->where('created_at', '<', $this->utcStartOf($filters['dto'])->addDay());
        }
        if (! empty($filters['q'])) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filters['q']).'%';
            $query->where(fn (Builder $q) => $q->where('description', 'like', $term)->orWhere('properties', 'like', $term));
        }
        if ($record = $this->parseRecord($filters['record'] ?? null)) {
            $this->whereRecords($query, [$record]);
        }

        $page = $query->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();
        $page->setCollection($this->present($page->getCollection()));

        return $page;
    }

    /** Options of the log page's filters. */
    public function filterOptions(): array
    {
        return [
            'users' => User::orderBy('name')->get(['id', 'name']),
            'modules' => ActivitySubjects::MODULES,
            'events' => self::EVENTS,
        ];
    }

    /** "Order:12" -> [Order::class, 12], or null. */
    public function parseRecord(?string $record): ?array
    {
        if (! $record || ! preg_match('/^([A-Za-z]+):(\d+)$/', $record, $m)) {
            return null;
        }
        foreach (array_keys(ActivitySubjects::MODELS) as $class) {
            if (class_basename($class) === $m[1]) {
                return [$class, (int) $m[2]];
            }
        }

        return null;
    }

    public static function recordKey(string $class, $id): string
    {
        return class_basename($class).':'.$id;
    }

    /** One entry prepared for its detail page. */
    public function entry(int $id): object
    {
        return $this->present(collect([ActivityLog::findOrFail($id)]))->first();
    }

    // ------------------------------------------------------------------ History under a record

    /**
     * History block of a record page: who created it, who changed it last, and (with
     * $withEntries) the latest entries of the record and its lines.
     *
     * @param  array<int, array{0: class-string, 1: int}>  $subjects  the record first, then related records
     */
    public function history(array $subjects, bool $withEntries, int $limit = 25): ?array
    {
        $subjects = array_values(array_filter($subjects, fn ($s) => ! empty($s[1])));
        if (! $subjects) {
            return null;
        }
        [$mainClass, $mainId] = $subjects[0];

        $base = fn () => $this->whereRecords(ActivityLog::query(), $subjects);

        $created = ActivityLog::where('subject_type', $mainClass)->where('subject_id', $mainId)
            ->where('event', 'created')->orderBy('id')->first();
        $last = $base()->where(fn (Builder $q) => $q->whereNull('event')->orWhere('event', '!=', 'created')
            ->orWhere('subject_type', '!=', $mainClass)->orWhere('subject_id', '!=', $mainId))
            ->orderByDesc('id')->first();

        $record = $this->findRecord($mainClass, $mainId);
        $names = $this->userNames(collect([$created?->causer_id, $last?->causer_id, $record?->created_by ?? null])->filter()->unique()->all());

        $createdBy = $created ? ($names[$created->causer_id] ?? null) : ($record && $record->created_by ? ($names[$record->created_by] ?? null) : null);
        $createdAt = $created?->created_at ?? $record?->created_at;

        $data = [
            'record' => self::recordKey($mainClass, $mainId),
            'label' => ActivitySubjects::label($mainClass),
            'created_by' => $createdBy,
            'created_at' => $createdAt ? $this->localTime($createdAt) : null,
            'created_logged' => (bool) $created,
            'updated_by' => $last ? ($names[$last->causer_id] ?? null) : null,
            'updated_at' => $last ? $this->localTime($last->created_at) : null,
            'updated_what' => $last ? $this->actionText($last).' '.Str::lower(ActivitySubjects::label($last->subject_type)) : null,
            'record_updated_at' => ! $last && $record?->updated_at && $record->updated_at != $record->created_at ? $this->localTime($record->updated_at) : null,
            'entries' => null,
            'total' => 0,
        ];

        if ($withEntries) {
            $data['total'] = $base()->count();
            $data['entries'] = $this->present($base()->orderByDesc('id')->limit($limit)->get());
        }

        return $data;
    }

    /** Entries of these records (as subject) and of their lines (as parent). */
    private function whereRecords(Builder $query, array $subjects): Builder
    {
        $parents = ActivitySubjects::hasParentColumns();

        return $query->where(function (Builder $q) use ($subjects, $parents) {
            foreach ($subjects as [$class, $id]) {
                $q->orWhere(fn (Builder $s) => $s->where('subject_type', $class)->where('subject_id', $id));
                if ($parents) {
                    $q->orWhere(fn (Builder $s) => $s->where('parent_type', $class)->where('parent_id', $id));
                }
            }
        });
    }

    private function findRecord(string $class, int $id): ?Model
    {
        try {
            return $class::withoutGlobalScopes()->find($id);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------ Presentation

    /**
     * Adds to each entry: when (local time), user, module, action, record (label, reference, link),
     * parent document, and changes = list of [field, label, old, new] with ids shown as names.
     */
    public function present(Collection $entries): Collection
    {
        if ($entries->isEmpty()) {
            return $entries;
        }
        $users = $this->userNames($entries->where('causer_type', User::class)->pluck('causer_id')->filter()->unique()->all());

        // Current state of the records and parents (reference, link), one query per model
        $records = [];
        $wanted = [];
        foreach ($entries as $entry) {
            if ($entry->subject_type && $entry->subject_id) {
                $wanted[$entry->subject_type][] = $entry->subject_id;
            }
            if ($entry->parent_type ?? null) {
                $wanted[$entry->parent_type][] = $entry->parent_id;
            }
        }
        foreach ($wanted as $class => $ids) {
            $records[$class] = $this->loadRecords($class, array_unique($ids));
        }

        $lookups = $this->lookupValues($entries);
        $showNames = Gate::allows('customer-names');

        return $entries->map(function (ActivityLog $entry) use ($users, $records, $lookups, $showNames) {
            $props = $entry->properties ? $entry->properties->toArray() : [];
            $new = $props['attributes'] ?? [];
            $old = $props['old'] ?? [];
            $class = $entry->subject_type;
            $def = ActivitySubjects::MODELS[$class] ?? [];
            $current = $class ? ($records[$class][$entry->subject_id] ?? null) : null;

            $refColumn = $def['ref'] ?? null;
            $reference = $refColumn ? ($new[$refColumn] ?? $old[$refColumn] ?? $current?->{$refColumn} ?? null) : null;
            if ($class === Transaction::class) {
                $type = $new['transaction_type'] ?? $old['transaction_type'] ?? $current?->transaction_type;
                $reference = $type ? transactionLabel($type) : null;
            }

            $parent = null;
            if ($entry->parent_type ?? null) {
                $parentRecord = $records[$entry->parent_type][$entry->parent_id] ?? null;
                $parentRef = ActivitySubjects::MODELS[$entry->parent_type]['ref'] ?? null;
                $parent = (object) [
                    'label' => ActivitySubjects::label($entry->parent_type),
                    'reference' => $parentRef && $parentRecord ? $parentRecord->{$parentRef} : null,
                    'id' => $entry->parent_id,
                    'url' => $parentRecord ? $this->recordUrl($entry->parent_type, $parentRecord) : null,
                    'record' => self::recordKey($entry->parent_type, $entry->parent_id),
                ];
            }

            $changes = [];
            foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $field) {
                $private = $class === Customer::class && ! $showNames && in_array($field, self::CUSTOMER_PRIVATE, true);
                $changes[] = (object) [
                    'field' => $field,
                    'label' => $this->fieldLabel($field),
                    'old' => array_key_exists($field, $old) ? ($private ? 'hidden' : $this->displayValue($class, $field, $old[$field], $lookups)) : null,
                    'new' => array_key_exists($field, $new) ? ($private ? 'hidden' : $this->displayValue($class, $field, $new[$field], $lookups)) : null,
                    'has_old' => array_key_exists($field, $old),
                    'has_new' => array_key_exists($field, $new),
                ];
            }

            $at = $entry->created_at;

            return (object) [
                'id' => $entry->id,
                'at' => $at ? $this->localTime($at) : null,
                'at_iso' => $at ? $at->copy()->timezone(self::TIMEZONE)->format('Y-m-d H:i:s') : null,
                'user' => $entry->causer_id ? ($users[$entry->causer_id] ?? 'User #'.$entry->causer_id) : 'System',
                'user_id' => $entry->causer_id,
                'module' => ActivitySubjects::moduleLabel($class ? ActivitySubjects::module($class) : $entry->log_name),
                'event' => $entry->event,
                'action' => $this->actionText($entry),
                'badge' => match ($entry->event ?? ($entry->log_name === 'delete' ? 'deleted' : '')) {
                    'created' => 'badge-success',
                    'updated' => 'badge-info',
                    'deleted' => 'badge-danger',
                    'login', 'logout' => 'badge-light',
                    default => 'badge-secondary',
                },
                'description' => $entry->description,
                'subject_label' => ActivitySubjects::label($class),
                'subject_id' => $entry->subject_id,
                'reference' => $reference,
                'url' => $current ? $this->recordUrl($class, $current) : null,
                'record' => $class && $entry->subject_id ? self::recordKey($class, $entry->subject_id) : null,
                'parent' => $parent,
                'changes' => $changes,
                'extra' => collect($props)->except(['attributes', 'old'])->all(),
            ];
        });
    }

    private function actionText(ActivityLog $entry): string
    {
        if ($entry->event && isset(self::EVENTS[$entry->event])) {
            return self::EVENTS[$entry->event];
        }

        return $entry->log_name === 'delete' ? 'Deleted' : ucfirst((string) ($entry->event ?: $entry->description));
    }

    /** Records by id with the columns the reference and link need (deleted ones are simply missing). */
    private function loadRecords(string $class, array $ids): array
    {
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return [];
        }
        try {
            $model = new $class;

            return $class::withoutGlobalScopes()->whereIn($model->getKeyName(), $ids)->get()->keyBy($model->getKeyName())->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Page of a record, when it has one and the user may open it. */
    private function recordUrl(string $class, Model $record): ?string
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }
        $id = $record->getKey();

        if ($class === Stock::class || $class === StockAdjustment::class) {
            [$route, $target, $param] = match (true) {
                $record->table_name === 'stock_adjustments' => ['stockAdjustment.show', StockAdjustment::class, $id],
                (bool) $record->is_ptc_master => ['ptc.show', Stock::class, $id],
                (bool) $record->ptc_id => ['ptc.show', Stock::class, $record->ptc_id],
                (int) $record->stock_status === Stock::STATUS_GENERAL_ISSUANCE => ['generalIssuance.show', \App\Models\GeneralIssuance::class, (int) $record->stock_type === 1 ? $record->issue_id : $id],
                (int) $record->stock_status === Stock::STATUS_MACHINE_MATERIAL => ['mstock.show', \App\Models\MachineIssuance::class, $id],
                (int) $record->stock_type === 2 && in_array($record->table_name, ['employee', 'vendor'], true) => ['stock.show', Stock::class, $id],
                (int) $record->stock_type === 1 && (bool) $record->issue_id => ['rstock.show', Stock::class, $id],
                default => [null, null, null],
            };

            return $route && $user->can('show', $target) ? route($route, $param) : null;
        }
        if ($class === Transaction::class) {
            $route = ActivitySubjects::TRANSACTION_ROUTES[$record->transaction_to] ?? null;

            return $route && $user->can('show', Transaction::class) ? route($route, $id) : null;
        }
        if ($class === Vendor::class && (string) $record->vendor_type === '1') {
            return $user->can('contractors_show', Vendor::class) ? route('vendor.show2', $id) : null;
        }

        $view = ActivitySubjects::MODELS[$class]['view'] ?? null;
        if (! $view || ! Route::has($view[0]) || ! $user->can($view[1], $view[2])) {
            return null;
        }

        return route($view[0], $id);
    }

    private function fieldLabel(string $field): string
    {
        $label = Str::of($field)->replaceMatches('/_id$/', '')->replace('_', ' ')->title();

        return match ($field) {
            'created_by' => 'Created By',
            'cprice' => 'Last Purchase Price',
            'fname' => 'First Name',
            'lname' => 'Last Name',
            'qty', 'quantity' => 'Quantity',
            default => (string) $label,
        };
    }

    private function displayValue(?string $class, string $field, $value, array $lookups): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $value = (string) $value;
        $lookup = $this->lookupFor($class, $field);
        if ($lookup) {
            if (in_array($field, ['bank_id', 'payee_bank_id'], true) && $value === '0') {
                return 'Cash';
            }
            if ($value === '0') {
                return '—';
            }
            $name = $lookups[$lookup[0]][$value] ?? null;

            return $name !== null && $name !== '' ? $name.' (#'.$value.')' : '#'.$value;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $value)) {
            return Carbon::parse($value)->timezone(self::TIMEZONE)->format('d-m-Y h:i A');
        }

        return $value;
    }

    private function lookupFor(?string $class, string $field): ?array
    {
        if ($field === 'order_id') {
            return in_array($class, self::ORDER_ID_IS_ORDER, true) ? ['orders', 'order_id', 'order_no'] : null;
        }

        return self::LOOKUPS[$field] ?? null;
    }

    /** Names for every id column in these entries: table => [id => name], one query per table. */
    private function lookupValues(Collection $entries): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $props = $entry->properties ? $entry->properties->toArray() : [];
            foreach (['attributes', 'old'] as $side) {
                foreach ($props[$side] ?? [] as $field => $value) {
                    $lookup = is_scalar($value) && $value !== '' && (string) $value !== '0' ? $this->lookupFor($entry->subject_type, $field) : null;
                    if ($lookup && ctype_digit((string) $value)) {
                        $ids[$lookup[0]][$lookup[1]][$lookup[2]][] = (int) $value;
                    }
                }
            }
        }

        $names = [];
        foreach ($ids as $table => $byKey) {
            foreach ($byKey as $key => $byLabel) {
                foreach ($byLabel as $label => $values) {
                    $names[$table] = ($names[$table] ?? []) + $this->namesFrom($table, $key, $label, array_unique($values));
                }
            }
        }

        return $names;
    }

    private function namesFrom(string $table, string $key, string $label, array $ids): array
    {
        try {
            if ($label === 'customer') {
                return DB::table('customers')->whereIn('customer_id', $ids)->get(['customer_id', 'customer_no', 'fname', 'lname'])
                    ->mapWithKeys(fn ($c) => [$c->customer_id => customerLabel($c->customer_no, $c->fname, $c->lname)])->all();
            }
            if ($label === 'product_type') {
                return DB::table('product_types')
                    ->leftJoin('products', 'products.product_id', '=', 'product_types.product_id')
                    ->leftJoin('heads', 'heads.head_id', '=', 'product_types.size_id')
                    ->whereIn('product_types.product_type_id', $ids)
                    ->get(['product_types.product_type_id', 'products.name', 'products.article_no', 'heads.name as size'])
                    ->mapWithKeys(fn ($p) => [$p->product_type_id => trim(($p->article_no ? $p->article_no.' ' : '').$p->name.($p->size ? ' - '.$p->size : ''))])->all();
            }

            return DB::table($table)->whereIn($key, $ids)->pluck($label, $key)->map(fn ($v) => (string) $v)->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function userNames(array $ids): array
    {
        return $ids ? User::whereIn('id', $ids)->pluck('name', 'id')->all() : [];
    }

    /** d-m-Y h:i A in Asia/Karachi. */
    public function localTime($time): string
    {
        return Carbon::parse($time)->timezone(self::TIMEZONE)->format('d-m-Y h:i A');
    }

    /** Start of a local (Asia/Karachi) day in UTC, as stored. */
    private function utcStartOf(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date, self::TIMEZONE)->startOfDay()->timezone(config('app.timezone', 'UTC'));
    }
}
