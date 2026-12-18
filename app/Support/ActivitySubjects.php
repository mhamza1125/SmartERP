<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\Bank;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryBox;
use App\Models\DeliveryReturn;
use App\Models\DeliveryReturnItem;
use App\Models\Employee;
use App\Models\Head;
use App\Models\IGroup;
use App\Models\IGroupItem;
use App\Models\JournalVoucher;
use App\Models\Liability;
use App\Models\Machine;
use App\Models\Material;
use App\Models\MProcess;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PackingCarton;
use App\Models\PackingList;
use App\Models\PartyPrice;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductMaterial;
use App\Models\ProductType;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Receive;
use App\Models\ReceiveMaterial;
use App\Models\ReturnMaterial;
use App\Models\Returns;
use App\Models\Role;
use App\Models\Salary;
use App\Models\Settings;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Models\StockBatch;
use App\Models\StockBatchTransfer;
use App\Models\StockItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WorkHoliday;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Contracts\Activity;

/**
 * What the Activity Log knows about each logged model (trait App\Models\Concerns\LogsChanges, plus
 * the few models with their own Spatie options):
 *  - module: the activity_log.log_name and the Module filter of the Activity Log page
 *  - label:  how a record is named ("Order", "Order Line")
 *  - parent: [parent model, foreign key column] for lines, so a line change also shows in the
 *            history of its document (activity_log.parent_type / parent_id)
 *  - ref:    the column that names the record (order_no, name...) on the log page
 *  - view:   [route, policy ability, policy target] of the record's own page, when it has one
 *
 * PAGES maps a record page (route name) to the records whose history is shown under it
 * (partial activityHistory, ActivityHistoryComposer).
 */
final class ActivitySubjects
{
    public const MODULES = [
        'order' => 'Orders',
        'delivery' => 'Deliveries & Packing',
        'customer' => 'Customers',
        'purchase' => 'Purchasing',
        'vendor' => 'Vendors & Contractors',
        'stock' => 'Stock & PTC',
        'product' => 'Products',
        'material' => 'Materials',
        'machine' => 'Machines',
        'finance' => 'Finance',
        'hr' => 'HR & Payroll',
        'settings' => 'Settings',
        'auth' => 'Login / Logout',
        'delete' => 'Deletions',
    ];

    public const MODELS = [
        Order::class => ['module' => 'order', 'label' => 'Order', 'ref' => 'order_no', 'view' => ['order.show', 'show', Order::class]],
        OrderItem::class => ['module' => 'order', 'label' => 'Order Line', 'parent' => [Order::class, 'order_id']],

        Delivery::class => ['module' => 'delivery', 'label' => 'Delivery', 'ref' => 'delivery_no', 'view' => ['delivery.show', 'show', Delivery::class]],
        DeliveryBox::class => ['module' => 'delivery', 'label' => 'Delivery Vehicle', 'ref' => 'vehicle_no', 'parent' => [Delivery::class, 'delivery_id']],
        DeliveryReturn::class => ['module' => 'delivery', 'label' => 'Delivery Return', 'ref' => 'return_no', 'view' => ['delivery-return.show', 'show', Delivery::class]],
        DeliveryReturnItem::class => ['module' => 'delivery', 'label' => 'Delivery Return Line', 'parent' => [DeliveryReturn::class, 'delivery_return_id']],
        PackingList::class => ['module' => 'delivery', 'label' => 'Packing List', 'view' => ['packingList.show', 'show', Delivery::class]],
        PackingCarton::class => ['module' => 'delivery', 'label' => 'Packing Carton', 'parent' => [PackingList::class, 'packing_list_id']],

        Customer::class => ['module' => 'customer', 'label' => 'Customer', 'ref' => 'customer_no', 'view' => ['customer.show', 'show', Customer::class]],

        Purchase::class => ['module' => 'purchase', 'label' => 'Purchase', 'ref' => 'purchase_no', 'view' => ['purchase.show', 'show', Purchase::class]],
        PurchaseItem::class => ['module' => 'purchase', 'label' => 'Purchase Line', 'parent' => [Purchase::class, 'purchase_id']],
        MProcess::class => ['module' => 'purchase', 'label' => 'Material Processing Line', 'parent' => [Purchase::class, 'purchase_id']],
        Receive::class => ['module' => 'purchase', 'label' => 'Purchase Receiving', 'ref' => 'receive_no', 'view' => ['receive.show', 'show', Receive::class]],
        ReceiveMaterial::class => ['module' => 'purchase', 'label' => 'Receiving Line', 'parent' => [Receive::class, 'receive_id']],
        Returns::class => ['module' => 'purchase', 'label' => 'Purchase Return', 'ref' => 'return_no', 'view' => ['return.show', 'show', Returns::class]],
        ReturnMaterial::class => ['module' => 'purchase', 'label' => 'Purchase Return Line', 'parent' => [Returns::class, 'return_id']],
        PartyPrice::class => ['module' => 'purchase', 'label' => 'Vendor / Customer Price'],

        Vendor::class => ['module' => 'vendor', 'label' => 'Vendor / Contractor', 'ref' => 'vendor_no', 'view' => ['vendor.show', 'show', Vendor::class]],

        Stock::class => ['module' => 'stock', 'label' => 'Stock Record', 'ref' => 'stock_no'],
        StockAdjustment::class => ['module' => 'stock', 'label' => 'Stock Adjustment', 'ref' => 'stock_no', 'view' => ['stockAdjustment.show', 'show', StockAdjustment::class]],
        StockItem::class => ['module' => 'stock', 'label' => 'Stock Line', 'parent' => [Stock::class, 'stock_id']],
        IGroup::class => ['module' => 'stock', 'label' => 'Issuance Group', 'ref' => 'igroup_no', 'view' => ['igroup.show', 'show', Stock::class]],
        IGroupItem::class => ['module' => 'stock', 'label' => 'Issuance Group Line', 'parent' => [IGroup::class, 'igroup_id']],
        StockBatch::class => ['module' => 'stock', 'label' => 'Stock Batch', 'ref' => 'batch_no', 'view' => ['batch.show', 'show', StockBatch::class]],
        StockBatchTransfer::class => ['module' => 'stock', 'label' => 'Batch Transfer'],

        Product::class => ['module' => 'product', 'label' => 'Product', 'ref' => 'article_no', 'view' => ['product.show', 'show', Product::class]],
        ProductType::class => ['module' => 'product', 'label' => 'Product Size', 'parent' => [Product::class, 'product_id']],
        ProductCost::class => ['module' => 'product', 'label' => 'Product Wage', 'parent' => [Product::class, 'product_id']],
        ProductMaterial::class => ['module' => 'product', 'label' => 'Bill of Materials Line', 'parent' => [ProductType::class, 'product_type_id']],

        Material::class => ['module' => 'material', 'label' => 'Material', 'ref' => 'material_no', 'view' => ['material.show', 'show', Material::class]],
        Machine::class => ['module' => 'machine', 'label' => 'Machine', 'ref' => 'machine_no', 'view' => ['machine.show', 'show', Machine::class]],

        JournalVoucher::class => ['module' => 'finance', 'label' => 'Journal Voucher', 'ref' => 'jv_no', 'view' => ['journalVoucher.show', 'show', Transaction::class]],
        // A line of a journal voucher also shows in the voucher's history
        Transaction::class => ['module' => 'finance', 'label' => 'Transaction', 'ref' => 'transaction_type', 'parent' => [JournalVoucher::class, 'journal_voucher_id']],
        Bank::class => ['module' => 'finance', 'label' => 'Bank Account', 'ref' => 'account_title'],
        Asset::class => ['module' => 'finance', 'label' => 'Asset Entry', 'ref' => 'asset_name'],
        Liability::class => ['module' => 'finance', 'label' => 'Liability Entry', 'ref' => 'asset_name'],

        Employee::class => ['module' => 'hr', 'label' => 'Employee', 'ref' => 'employee_no', 'view' => ['employee.show', 'show', Employee::class]],
        Salary::class => ['module' => 'hr', 'label' => 'Salary', 'parent' => [Employee::class, 'employee_id']],
        Payroll::class => ['module' => 'hr', 'label' => 'Payroll', 'ref' => 'month'],
        PayrollItem::class => ['module' => 'hr', 'label' => 'Payroll Line', 'parent' => [Payroll::class, 'payroll_id']],
        WorkHoliday::class => ['module' => 'hr', 'label' => 'Work Holiday', 'ref' => 'description'],

        Head::class => ['module' => 'settings', 'label' => 'Head', 'ref' => 'name'],
        Category::class => ['module' => 'settings', 'label' => 'Category', 'ref' => 'name'],
        Company::class => ['module' => 'settings', 'label' => 'Company', 'ref' => 'name', 'view' => ['company.show', 'show', Settings::class]],
        Role::class => ['module' => 'settings', 'label' => 'Role', 'ref' => 'name'],
        User::class => ['module' => 'settings', 'label' => 'User', 'ref' => 'name'],
    ];

    /**
     * Record page (route name) => [model class, how its route parameter finds the record].
     * 'id' = the parameter is the record's key; a closure gets the parameter and returns the key.
     * Lines of the record (parent_type / parent_id) are included automatically.
     */
    public static function pages(): array
    {
        $stockOfDelivery = fn ($id) => Delivery::whereKey($id)->value('stock_id');
        $payrollOfMonth = fn ($month) => Payroll::where('month', $month)->value('payroll_id');

        return [
            'order.show' => [[Order::class, 'id']],
            'delivery.show' => [[Delivery::class, 'id'], [Stock::class, $stockOfDelivery]],
            'delivery-return.show' => [[DeliveryReturn::class, 'id']],
            'packingList.show' => [[PackingList::class, 'id']],
            'customer.show' => [[Customer::class, 'id']],
            'purchase.show' => [[Purchase::class, 'id']],
            'mprocess.show' => [[Purchase::class, 'id']],
            'receive.show' => [[Receive::class, 'id']],
            'return.show' => [[Returns::class, 'id']],
            'vendor.show' => [[Vendor::class, 'id']],
            'vendor.show2' => [[Vendor::class, 'id']],
            'stock.show' => [[Stock::class, 'id']],
            'mstock.show' => [[Stock::class, 'id']],
            'ptc.show' => [[Stock::class, 'id']],
            'rstock.show' => [[Stock::class, 'id']],
            'stockAdjustment.show' => [[StockAdjustment::class, 'id'], [Stock::class, 'id']],
            'generalIssuance.show' => [[Stock::class, 'id']],
            'igroup.show' => [[IGroup::class, 'id']],
            'batch.show' => [[StockBatch::class, 'id']],
            'product.show' => [[Product::class, 'id']],
            'productCost.show' => [[Product::class, 'id']],
            'productMaterial.show' => [[ProductType::class, 'id']],
            'material.show' => [[Material::class, 'id']],
            'machine.show' => [[Machine::class, 'id']],
            'employee.show' => [[Employee::class, 'id']],
            'payroll.info' => [[Payroll::class, $payrollOfMonth]],
            'company.show' => [[Company::class, 'id']],
            'transaction.showEPayment' => [[Transaction::class, 'id']],
            'transaction.showVPayment' => [[Transaction::class, 'id']],
            'transaction.showCPayment' => [[Transaction::class, 'id']],
            'transaction.showOPayment' => [[Transaction::class, 'id']],
            'transaction.showExpense' => [[Transaction::class, 'id']],
            'journalVoucher.show' => [[JournalVoucher::class, 'id']],
            'transaction.showGeneralVoucher' => [[Transaction::class, 'id']],
            'transaction.showBRS' => [[Transaction::class, 'id']],
            'transaction.showTransfer' => [[Transaction::class, 'id']],
        ];
    }

    /** The view page of a transaction by its transaction_to (same map as transactionViewButton). */
    public const TRANSACTION_ROUTES = [
        'employee' => 'transaction.showEPayment',
        'vendor' => 'transaction.showVPayment',
        'contractor' => 'transaction.showCPayment',
        'expense' => 'transaction.showExpense',
        'customer' => 'transaction.showOPayment',
        'generalVoucher' => 'transaction.showGeneralVoucher',
        'transfer' => 'transaction.showTransfer',
        'brs' => 'transaction.showBRS',
        'admin' => 'transaction.showBRS',
    ];

    public static function module(string $class): string
    {
        return self::MODELS[$class]['module'] ?? 'default';
    }

    public static function label(?string $class): string
    {
        if ($class === null || $class === '') {
            return '';
        }

        return self::MODELS[$class]['label'] ?? class_basename($class);
    }

    public static function moduleLabel(?string $module): string
    {
        return self::MODULES[$module] ?? ucfirst((string) $module);
    }

    /** Model classes of one module (for the Module filter). */
    public static function classesOf(string $module): array
    {
        return array_keys(array_filter(self::MODELS, fn ($def) => $def['module'] === $module));
    }

    /**
     * Called for every logged model event (LogsChanges::tapActivity): ties a line to its
     * document. Skipped while the parent columns' migration has not run, so saving never fails.
     */
    public static function tap(Activity $activity, Model $model): void
    {
        $parent = self::MODELS[get_class($model)]['parent'] ?? null;
        if (! $parent || ! self::hasParentColumns()) {
            return;
        }
        [$parentClass, $column] = $parent;
        $parentId = $model->getAttribute($column) ?: $model->getOriginal($column);
        if ($parentId) {
            $activity->parent_type = $parentClass;
            $activity->parent_id = (int) $parentId;
        }
    }

    private static ?bool $parentColumns = null;

    public static function hasParentColumns(): bool
    {
        if (self::$parentColumns === null) {
            try {
                self::$parentColumns = Schema::hasColumn(config('activitylog.table_name', 'activity_log'), 'parent_id');
            } catch (\Throwable $e) {
                self::$parentColumns = false;
            }
        }

        return self::$parentColumns;
    }

    /** For tests: forget the cached column check. */
    public static function flushCache(): void
    {
        self::$parentColumns = null;
    }
}
