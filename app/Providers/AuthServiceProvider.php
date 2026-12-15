<?php

namespace App\Providers;

use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\Liability;
use App\Models\GeneralIssuance;
use App\Models\MachineIssuance;
use App\Models\StockAdjustment;
use App\Models\Bank;
use App\Models\Category;
use App\Models\Head;
use App\Models\User;
use App\Models\Order;
use App\Models\Stock;
use App\Models\StockBatch;
use App\Models\Vendor;
use App\Models\Machine;
use App\Models\Product;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Employee;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\Receive;
use App\Models\Returns;
use App\Models\Attendance;
use App\Models\Settings;
use App\Models\Transaction;
use App\Policies\ActivityLogPolicy;
use App\Policies\AssetPolicy;
use App\Policies\LiabilityPolicy;
use App\Policies\GeneralIssuancePolicy;
use App\Policies\MachineIssuancePolicy;
use App\Policies\StockAdjustmentPolicy;
use App\Policies\BankPolicy;
use App\Policies\AdminPolicy;
use App\Policies\CategoryPolicy;
use App\Policies\HeadPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ReceivePolicy;
use App\Policies\ReturnPolicy;
use App\Policies\StockPolicy;
use App\Policies\StockBatchPolicy;
use App\Policies\VendorPolicy;
use App\Policies\MachinePolicy;
use App\Policies\ProductPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\DeliveryPolicy;
use App\Policies\EmployeePolicy;
use App\Policies\MaterialPolicy;
use App\Policies\PurchasePolicy;
use App\Policies\AttendancePolicy;
use App\Policies\SettingsPolicy;
use App\Policies\TransactionPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        User::class        => AdminPolicy::class,
        ActivityLog::class => ActivityLogPolicy::class,
        Asset::class       => AssetPolicy::class,
        Liability::class   => LiabilityPolicy::class,
        StockAdjustment::class => StockAdjustmentPolicy::class,
        MachineIssuance::class => MachineIssuancePolicy::class,
        GeneralIssuance::class => GeneralIssuancePolicy::class,
        Material::class    => MaterialPolicy::class,
        Bank::class        => BankPolicy::class,
        Product::class     => ProductPolicy::class,
        Customer::class    => CustomerPolicy::class,
        Employee::class    => EmployeePolicy::class,
        Vendor::class      => VendorPolicy::class,
        Delivery::class    => DeliveryPolicy::class,
        Machine::class     => MachinePolicy::class,
        Order::class       => OrderPolicy::class,
        Stock::class       => StockPolicy::class,
        StockBatch::class  => StockBatchPolicy::class,
        Purchase::class    => PurchasePolicy::class,
        Transaction::class => TransactionPolicy::class,
        Attendance::class  => AttendancePolicy::class,
        Settings::class    => SettingsPolicy::class,
        Receive::class     => ReceivePolicy::class,
        Returns::class     => ReturnPolicy::class,
        Category::class    => CategoryPolicy::class,
        Head::class        => HeadPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        // The system Admin role (role id 1) passes every check. This is the only role-based rule:
        // it keeps the Admin from being locked out (e.g. of Roles & Permissions) and covers
        // permissions added later. Every other role is decided by the policies, i.e. by the
        // permissions ticked for it under Settings > Roles & Permissions.
        // Abilities the Admin role does not pass automatically: decided by their own gate only
        $notForEveryAdmin = ['reset-test-data'];
        Gate::before(fn (User $user, string $ability) => $user->isAdmin() && ! in_array($ability, $notForEveryAdmin, true) ? true : null);

        // Settings > Reset Test Data: only the one main admin account (User::isSuperAdmin), never a
        // role permission (user decision 2026-12-15)
        Gate::define('reset-test-data', fn (User $user) => $user->isSuperAdmin());

        // Customer names on the cash / bank / transaction pages: Admin only (Gate::before above);
        // everyone else sees the customer number (customerLabel()). User decision 2026-12-10: the
        // accountant must not see customer details; permissions were left unchanged.
        Gate::define('customer-names', fn (User $user) => false);

        // Every check goes through the model policies above (permission names stored per role in
        // permission_role, editable under Settings > Roles & Permissions). Role-based generic gates
        // (show / create / edit / delete by role id) were removed so permissions are never
        // decided by a hard-coded role.
    }
}
