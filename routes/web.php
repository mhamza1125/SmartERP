<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\LiabilityController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\WorkHolidayController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\HeadController;
use App\Http\Controllers\IGroupController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\MProcessController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PartyPriceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductCostController;
use App\Http\Controllers\ProductMaterialController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReceiveController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\DeliveryReturnController;
use App\Http\Controllers\JournalVoucherController;
use App\Http\Controllers\PackingListController;
use App\Http\Controllers\StockBatchController;
use App\Http\Controllers\GeneralIssuanceController;
use App\Http\Controllers\StockAdjustmentController;
use Illuminate\Support\Facades\Route;

// --------------------------------------
// ---------- Auth Controllers ----------
// --------------------------------------
Route::get('/', [AuthController::class, 'index']);
Route::get('/login', [AuthController::class, 'index'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.store');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

Route::group(['middleware' => 'auth'], function () {
    Route::group([
        'middleware' => ['auth', 'super_admin'],
    ], function () {
        // Settings > Reset Test Data (destructive). Only the one main admin account (User::isSuperAdmin,
        // config app.super_admin_user_id; user decision 2026-12-15): super_admin here + in the controller
        // and the reset-test-data gate. Not a role permission.
        Route::get('/settings/reset-data', [\App\Http\Controllers\DataResetController::class, 'index'])->name('data-reset.index');
        Route::post('/settings/reset-data', [\App\Http\Controllers\DataResetController::class, 'run'])->name('data-reset.run');
    });
});

// ---------------------------------------
// ---------- Other Controllers ----------
// ---------------------------------------

// General / Admin
Route::get('/admin', [AdminController::class, 'index'])->name('admin');
Route::get('/user', [AdminController::class, 'user'])->name('user');
Route::post('/user', [AuthController::class, 'store'])->name('user.store');
Route::post('/user/{id}', [AuthController::class, 'update'])->name('user.update');
Route::get('/user/{id}/delete-check', [AdminController::class, 'userDeleteCheck'])->name('user.deleteCheck');
Route::delete('/user/{id}', [AdminController::class, 'userDestroy'])->name('user.destroy');
Route::post('/image/{id}/{dir}', [ImageController::class, 'destroy'])->name('image.delete');

// Roles & Permissions
Route::get('/role', [AdminController::class, 'role'])->name('role');
Route::get('/addRole', [AdminController::class, 'create'])->name('role.add');
Route::post('/role', [AdminController::class, 'store'])->name('role.store');
Route::get('/editRole/{id}', [AdminController::class, 'edit'])->name('role.edit');
Route::post('/role/{id}', [AdminController::class, 'update'])->name('role.update');
Route::get('/role/{id}/delete-check', [AdminController::class, 'roleDeleteCheck'])->name('role.deleteCheck');
Route::delete('/role/{id}', [AdminController::class, 'roleDestroy'])->name('role.destroy');

// Attendance
Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance');
Route::post('/attendance', [AttendanceController::class, 'index'])->name('attendance.filter');
Route::get('/asummary', [AttendanceController::class, 'asummary'])->name('attendance.summary');
Route::post('/asummary', [AttendanceController::class, 'asummary'])->name('attendance.summary');
// Work Holidays (company-wide paid holidays; attendance + payroll read them)
Route::get('/work-holidays', [WorkHolidayController::class, 'index'])->name('holiday.index');
Route::post('/work-holidays', [WorkHolidayController::class, 'store'])->name('holiday.store');
Route::put('/work-holidays/{id}', [WorkHolidayController::class, 'update'])->name('holiday.update');
Route::get('/work-holidays/{id}/delete-check', [WorkHolidayController::class, 'deleteCheck'])->name('holiday.deleteCheck');
Route::delete('/work-holidays/{id}', [WorkHolidayController::class, 'destroy'])->name('holiday.destroy');
// Head
Route::get('/head', [HeadController::class, 'index'])->name('head');
Route::get('/headType', [HeadController::class, 'headType'])->name('head.headType');
Route::get('/addHead', [HeadController::class, 'create'])->name('head.add');
Route::post('/head', [HeadController::class, 'store'])->name('head.store');
Route::post('/head/{id}', [HeadController::class, 'update'])->name('head.update');
Route::get('/head/{id}/delete-check', [HeadController::class, 'deleteCheck'])->name('head.deleteCheck');
Route::delete('/head/{id}', [HeadController::class, 'destroy'])->name('head.destroy');

// Category
Route::get('/category', [CategoryController::class, 'index'])->name('category');
Route::get('/addCategory', [CategoryController::class, 'create'])->name('category.add');
Route::post('/category', [CategoryController::class, 'store'])->name('category.store');
Route::post('/category/{id}', [CategoryController::class, 'update'])->name('category.update');
Route::get('/category/{id}/delete-check', [CategoryController::class, 'deleteCheck'])->name('category.deleteCheck');
Route::delete('/category/{id}', [CategoryController::class, 'destroy'])->name('category.destroy');

// Customer
Route::get('/customer', [CustomerController::class, 'index'])->name('customer');
Route::get('/addCustomer', [CustomerController::class, 'create'])->name('customer.add');
Route::post('/customer', [CustomerController::class, 'store'])->name('customer.store');
Route::get('/customer/{id}', [CustomerController::class, 'show'])->name('customer.show');
Route::get('/editCustomer/{id}', [CustomerController::class, 'edit'])->name('customer.edit');
Route::post('/customer/{id}', [CustomerController::class, 'update'])->name('customer.update');
Route::get('/customer/{id}/delete-check', [CustomerController::class, 'deleteCheck'])->name('customer.deleteCheck');
Route::delete('/customer/{id}', [CustomerController::class, 'destroy'])->name('customer.destroy');
Route::get('/cLedger/{id}', [CustomerController::class, 'detail'])->name('customer.detail');
Route::post('/cLedger/{id}', [CustomerController::class, 'detail'])->name('customer.filter');

// Employee
Route::get('/employee', [EmployeeController::class, 'index'])->name('employee');
Route::get('/addEmployee', [EmployeeController::class, 'create'])->name('employee.add');
Route::post('/employee', [EmployeeController::class, 'store'])->name('employee.store');
Route::get('/employee/{id}', [EmployeeController::class, 'show'])->name('employee.show');
Route::get('/editEmployee/{id}', [EmployeeController::class, 'edit'])->name('employee.edit');
Route::post('/employee/{id}', [EmployeeController::class, 'update'])->name('employee.update');
Route::get('/employee/{id}/delete-check', [EmployeeController::class, 'deleteCheck'])->name('employee.deleteCheck');
Route::delete('/employee/{id}', [EmployeeController::class, 'destroy'])->name('employee.destroy');
Route::get('/eLedger/{id}', [EmployeeController::class, 'detail'])->name('employee.detail');
Route::post('/eLedger/{id}', [EmployeeController::class, 'detail'])->name('employee.filter');

// Payroll
Route::get('/payroll', [PayrollController::class, 'index'])->name('payroll.index');
Route::get('/payroll/create', [PayrollController::class, 'create'])->name('payroll.create');
Route::post('/payroll', [PayrollController::class, 'store'])->name('payroll.store');
Route::get('/payroll/{month}/info', [PayrollController::class, 'info'])->name('payroll.info');
Route::get('/payroll/{month}/edit', [PayrollController::class, 'edit'])->name('payroll.edit');
Route::put('/payroll/{month}', [PayrollController::class, 'update'])->name('payroll.update');
// Pay Remaining: pay the employees not yet paid in a started month (create permission; paid lines locked)
Route::get('/payroll/{month}/pay', [PayrollController::class, 'pay'])->name('payroll.pay');
Route::post('/payroll/{month}/pay', [PayrollController::class, 'payStore'])->name('payroll.payStore');
Route::get('/payroll/bank-balance/{bankId}', [PayrollController::class, 'getBankBalance'])->name('payroll.bankBalance');
Route::get('/payroll/{month}/print', [PayrollController::class, 'printMonth'])->name('payroll.print');
Route::get('/payroll/slip/{item}', [PayrollController::class, 'printSlip'])->name('payroll.slip');
Route::get('/payroll/{month}/slips', [PayrollController::class, 'printSlips'])->name('payroll.slips');
Route::get('/payroll/{month}/vouchers', [PayrollController::class, 'printVouchers'])->name('payroll.vouchers');
Route::get('/payroll/{month}/delete-check', [PayrollController::class, 'deleteCheck'])->name('payroll.deleteCheck');
Route::delete('/payroll/{month}', [PayrollController::class, 'destroy'])->name('payroll.destroy');

// Vendor
// Route::get('/vendor', [VendorController::class, 'index'])->name('vendor');
Route::get('/vendor', [VendorController::class, 'vendor'])->name('vendor');
Route::get('/contractor', [VendorController::class, 'contractor'])->name('contractor');
Route::get('/addVendor', [VendorController::class, 'create'])->name('vendor.add');
Route::get('/addContractor', [VendorController::class, 'create2'])->name('vendor.add2');
Route::post('/vendor', [VendorController::class, 'store'])->name('vendor.store');
Route::get('/vendor/{id}', [VendorController::class, 'show'])->name('vendor.show');
Route::get('/contractor/{id}', [VendorController::class, 'show2'])->name('vendor.show2');
Route::get('/editVendor/{id}', [VendorController::class, 'edit'])->name('vendor.edit');
Route::get('/editContractor/{id}', [VendorController::class, 'edit2'])->name('vendor.edit2');
Route::post('/vendor/{id}', [VendorController::class, 'update'])->name('vendor.update');
Route::get('/vendor/{id}/delete-check', [VendorController::class, 'deleteCheck'])->name('vendor.deleteCheck');
Route::delete('/vendor/{id}', [VendorController::class, 'destroy'])->name('vendor.destroy');
Route::get('/vLedger/{id}', [VendorController::class, 'detail'])->name('vendor.detail');
Route::post('/vLedger/{id}', [VendorController::class, 'detail'])->name('vendor.filter');

// Material
Route::get('/material', [MaterialController::class, 'index'])->name('material');
Route::get('/addMaterial', [MaterialController::class, 'create'])->name('material.add');
Route::post('/material', [MaterialController::class, 'store'])->name('material.store');
Route::get('/material/{id}', [MaterialController::class, 'show'])->name('material.show');
Route::get('/editMaterial/{id}', [MaterialController::class, 'edit'])->name('material.edit');
Route::post('/material/{id}', [MaterialController::class, 'update'])->name('material.update');
Route::get('/material/{id}/delete-check', [MaterialController::class, 'deleteCheck'])->name('material.deleteCheck');
Route::delete('/material/{id}', [MaterialController::class, 'destroy'])->name('material.destroy');
Route::get('/reports/material-ledger', [MaterialController::class, 'detail'])->name('material.detail');
Route::post('/reports/material-ledger', [MaterialController::class, 'detail'])->name('material.filter');
Route::get('/reports/material-ledger/print', [MaterialController::class, 'printMaterialDetail'])->name('material.detail.print');
// Vendor (buying) / customer (selling) prices: set on the material / product page, read by the purchase / order forms
Route::get('/reports/price-changes/{partyType}', [PartyPriceController::class, 'changes'])
    ->whereIn('partyType', ['vendor', 'customer'])->name('partyPrice.changes');
Route::get('/party-price/lookup', [PartyPriceController::class, 'lookup'])->name('partyPrice.lookup');
Route::post('/party-price', [PartyPriceController::class, 'store'])->name('partyPrice.store');
Route::get('/party-price/{id}/delete-check', [PartyPriceController::class, 'deleteCheck'])->name('partyPrice.deleteCheck');
Route::delete('/party-price/{id}', [PartyPriceController::class, 'destroy'])->name('partyPrice.destroy');
// Product Purchase Ledger (product purchases, returns and stock movements)
Route::get('/reports/product-movements', [ProductController::class, 'ledger'])->name('product.ledger');
Route::post('/reports/product-movements', [ProductController::class, 'ledger'])->name('product.ledger.filter');

// Machine
Route::get('/machine', [MachineController::class, 'index'])->name('machine');
Route::get('/addMachine', [MachineController::class, 'create'])->name('machine.add');
Route::post('/machine', [MachineController::class, 'store'])->name('machine.store');
Route::get('/machine/{id}', [MachineController::class, 'show'])->name('machine.show');
Route::get('/editMachine/{id}', [MachineController::class, 'edit'])->name('machine.edit');
Route::post('/machine/{id}', [MachineController::class, 'update'])->name('machine.update');
Route::get('/machine/{id}/delete-check', [MachineController::class, 'deleteCheck'])->name('machine.deleteCheck');
Route::delete('/machine/{id}', [MachineController::class, 'destroy'])->name('machine.destroy');

// Product
Route::get('/product', [ProductController::class, 'index'])->name('product');
Route::get('/addProduct', [ProductController::class, 'create'])->name('product.add');
Route::post('/product', [ProductController::class, 'store'])->name('product.store');
Route::post('/product/size', [ProductController::class, 'storeSize'])->name('product.size.store');
Route::get('/product/{id}', [ProductController::class, 'show'])->name('product.show');
Route::get('/editProduct/{id}', [ProductController::class, 'edit'])->name('product.edit');
Route::post('/product/{id}', [ProductController::class, 'update'])->name('product.update');
Route::get('/product/{id}/delete-check', [ProductController::class, 'deleteCheck'])->name('product.deleteCheck');
Route::delete('/product/{id}', [ProductController::class, 'destroy'])->name('product.destroy');
Route::get('/product/{id}/ptc', [ProductController::class, 'printPTC'])->name('product.ptc');

// Order
Route::get('/order', [OrderController::class, 'index'])->name('order');
Route::get('/addOrder', [OrderController::class, 'create'])->name('order.add');
Route::post('/order', [OrderController::class, 'store'])->name('order.store');
Route::get('/order/{id}', [OrderController::class, 'show'])->name('order.show');
Route::get('/orderEst/{id}', [OrderController::class, 'estimate'])->name('order.estimate');
Route::get('/orderStatus/{id}', [OrderController::class, 'status'])->name('order.status');
Route::get('/editOrder/{id}', [OrderController::class, 'edit'])->name('order.edit');
Route::post('/order/{id}', [OrderController::class, 'update'])->name('order.update');
Route::post('/orderStatus/{id}', [OrderController::class, 'updateStatus'])->name('order.updateStatus');
Route::get('/order/{id}/delete-check', [OrderController::class, 'deleteCheck'])->name('order.deleteCheck');
Route::delete('/order/{id}', [OrderController::class, 'destroy'])->name('order.destroy');
Route::post('/generateJobNumber', [OrderController::class, 'generateJobNumberAjax'])->name('generateJobNumber');

// Delivery
Route::get('/delivery', [DeliveryController::class, 'index'])->name('delivery');
Route::get('/addDelivery/{id?}', [DeliveryController::class, 'create2'])->name('delivery.add');
Route::post('/addDelivery/{id?}', [DeliveryController::class, 'create2'])->name('delivery.add');
Route::post('/delivery', [DeliveryController::class, 'store'])->name('delivery.store');
Route::get('/delivery/{id}', [DeliveryController::class, 'show'])->name('delivery.show');
Route::get('/editDelivery/{id}', [DeliveryController::class, 'edit'])->name('delivery.edit');
Route::post('/delivery/{id}', [DeliveryController::class, 'update'])->name('delivery.update');
Route::post('/deliveryStatus/{id}/{status}', [DeliveryController::class, 'updateStatus'])->name('delivery.updateStatus');
Route::get('/delivery/{id}/delete-check', [DeliveryController::class, 'deleteCheck'])->name('delivery.deleteCheck');
Route::delete('/delivery/{id}', [DeliveryController::class, 'destroy'])->name('delivery.destroy');

// AJAX Routes for Multi-Order Delivery
Route::get('/ajax/customer-orders/{customer_id}', [DeliveryController::class, 'getCustomerOrders'])->name('ajax.customer-orders');

// Packing List
Route::get('/packingList', [PackingListController::class, 'index'])->name('packingList');
Route::get('/packingList/create/{delivery_id}', [PackingListController::class, 'create'])->name('packingList.create');
Route::post('/packingList', [PackingListController::class, 'store'])->name('packingList.store');
Route::get('/packingList/{id}', [PackingListController::class, 'show'])->name('packingList.show');
Route::get('/packingList/{order_id}/print', [PackingListController::class, 'printPackingList'])->name('packingList.print');
Route::get('/editPackingList/{id}', [PackingListController::class, 'edit'])->name('packingList.edit');
Route::post('/packingList/{id}', [PackingListController::class, 'update'])->name('packingList.update');
Route::get('/packingList/{id}/delete-check', [PackingListController::class, 'deleteCheck'])->name('packingList.deleteCheck');
Route::delete('/packingList/{id}', [PackingListController::class, 'destroy'])->name('packingList.destroy');

// Product Material
Route::get('/productMaterial', [ProductMaterialController::class, 'index'])->name('productMaterial');
// Route::get('/addProductMaterial', [ProductMaterialController::class, 'create'])->name('productMaterial.add');
Route::get('/addProductMaterial/{id}', [ProductMaterialController::class, 'create2'])->name('productMaterial.add');
Route::post('/addProductMaterial/{id}', [ProductMaterialController::class, 'create2'])->name('productMaterial.add');
Route::post('/productMaterial', [ProductMaterialController::class, 'store'])->name('productMaterial.store');
Route::get('/productMaterial/{id}', [ProductMaterialController::class, 'show'])->name('productMaterial.show');
Route::get('/editProductMaterial/{id}', [ProductMaterialController::class, 'edit'])->name('productMaterial.edit');
Route::post('/productMaterial/{id}', [ProductMaterialController::class, 'update'])->name('productMaterial.update');

// Material Processing
Route::get('/mprocess', [MProcessController::class, 'index'])->name('mprocess');
Route::get('/addMProcess', [MProcessController::class, 'create'])->name('mprocess.add');
Route::post('/mprocess', [MProcessController::class, 'store'])->name('mprocess.store');
Route::get('/mprocess/{id}', [MProcessController::class, 'show'])->name('mprocess.show');
Route::get('/editMProcess/{id}', [MProcessController::class, 'edit'])->name('mprocess.edit');
Route::post('/mprocess/{id}', [MProcessController::class, 'update'])->name('mprocess.update');
Route::get('/mprocess/{id}/delete-check', [MProcessController::class, 'deleteCheck'])->name('mprocess.deleteCheck');
Route::delete('/mprocess/{id}', [MProcessController::class, 'destroy'])->name('mprocess.destroy');

// Purchase
Route::get('/purchase', [PurchaseController::class, 'index'])->name('purchase');
Route::get('/addPurchase', [PurchaseController::class, 'create'])->name('purchase.add');
Route::post('/purchase', [PurchaseController::class, 'store'])->name('purchase.store');
Route::get('/purchase/{id}', [PurchaseController::class, 'show'])->name('purchase.show');
Route::get('/editPurchase/{id}', [PurchaseController::class, 'edit'])->name('purchase.edit');
Route::post('/purchase/{id}', [PurchaseController::class, 'update'])->name('purchase.update');
Route::get('/purchase/{id}/delete-check', [PurchaseController::class, 'deleteCheck'])->name('purchase.deleteCheck');
Route::delete('/purchase/{id}', [PurchaseController::class, 'destroy'])->name('purchase.destroy');
Route::get('/ajaxPMQty', [PurchaseController::class, 'ajaxPMQty'])->name('ajaxPMQty'); //Material Qty
Route::get('/ajaxOrderPurchaseItems', [PurchaseController::class, 'ajaxOrderPurchaseItems'])->name('ajaxOrderPurchaseItems'); //Items allowed for an order purchase
Route::get('/addProductPurchase', [PurchaseController::class, 'create2'])->name('productPurchase.add');
Route::get('/editProductPurchase/{id}', [PurchaseController::class, 'edit2'])->name('productPurchase.edit');
// Purchase Ledger: vendors, prices and purchases of one material / product (replaced the old ledger 2026-11-19)
Route::get('/reports/purchase-prices', [ReportController::class, 'purchaseHistory'])->name('purchase.ledger');

// Purchase Receive
Route::get('/receive', [ReceiveController::class, 'index'])->name('receive');
Route::get('/addReceive/{id}', [ReceiveController::class, 'create'])->name('receive.add');
Route::post('/addReceive/{id}', [ReceiveController::class, 'create'])->name('receive.add');
Route::post('/receive', [ReceiveController::class, 'store'])->name('receive.store');
Route::get('/receive/{id}', [ReceiveController::class, 'show'])->name('receive.show');
Route::get('/editReceive/{id}', [ReceiveController::class, 'edit'])->name('receive.edit');
Route::post('/receive/{id}', [ReceiveController::class, 'update'])->name('receive.update');
Route::post('/receiveStatus/{id}/{status}', [ReceiveController::class, 'updateStatus'])->name('receive.updateStatus');
Route::get('/receive/{id}/delete-check', [ReceiveController::class, 'deleteCheck'])->name('receive.deleteCheck');
Route::delete('/receive/{id}', [ReceiveController::class, 'destroy'])->name('receive.destroy');

// Purchase Return
Route::get('/return', [ReturnController::class, 'index'])->name('return');
Route::get('/addReturn/{id}', [ReturnController::class, 'create'])->name('return.add');
Route::post('/addReturn/{id}', [ReturnController::class, 'create'])->name('return.add');
Route::post('/return', [ReturnController::class, 'store'])->name('return.store');
Route::get('/return/{id}', [ReturnController::class, 'show'])->name('return.show');
Route::get('/editReturn/{id}', [ReturnController::class, 'edit'])->name('return.edit');
Route::post('/return/{id}', [ReturnController::class, 'update'])->name('return.update');
Route::get('/return/{id}/delete-check', [ReturnController::class, 'deleteCheck'])->name('return.deleteCheck');
Route::delete('/return/{id}', [ReturnController::class, 'destroy'])->name('return.destroy');

// Issuance Group
Route::get('/igroup', [IGroupController::class, 'index'])->name('igroup');
Route::get('/addIGroup', [IGroupController::class, 'create'])->name('igroup.add');
Route::post('/igroup', [IGroupController::class, 'store'])->name('igroup.store');
Route::get('/igroup/{id}', [IGroupController::class, 'show'])->name('igroup.show');
Route::get('/editIGroup/{id}', [IGroupController::class, 'edit'])->name('igroup.edit');
Route::post('/igroup/{id}', [IGroupController::class, 'update'])->name('igroup.update');

// Stock / Issuance
Route::get('/stock', [StockController::class, 'index'])->defaults('type', 'product')->name('stock');
// Stock adjustments: general increase / decrease of material or product stock (any stage, incl. rejection)
Route::get('/stock-adjustment', [StockAdjustmentController::class, 'index'])->name('stockAdjustment');
Route::get('/addStockAdjustment', [StockAdjustmentController::class, 'create'])->name('stockAdjustment.add');
Route::post('/stock-adjustment', [StockAdjustmentController::class, 'store'])->name('stockAdjustment.store');
Route::get('/stock-adjustment/{id}', [StockAdjustmentController::class, 'show'])->name('stockAdjustment.show');
Route::get('/stock-adjustment/{id}/delete-check', [StockAdjustmentController::class, 'deleteCheck'])->name('stockAdjustment.deleteCheck');
Route::delete('/stock-adjustment/{id}', [StockAdjustmentController::class, 'destroy'])->name('stockAdjustment.destroy');
// General issuance: material handed out for any purpose (no PTC / product), and what comes back
Route::prefix('general-issuance')->name('generalIssuance')->group(function () {
    Route::get('/', [GeneralIssuanceController::class, 'index']);
    Route::get('/add', [GeneralIssuanceController::class, 'create'])->name('.add');
    Route::post('/', [GeneralIssuanceController::class, 'store'])->name('.store');
    Route::get('/return/{returnId}/delete-check', [GeneralIssuanceController::class, 'returnDeleteCheck'])->name('.return.deleteCheck');
    Route::delete('/return/{returnId}', [GeneralIssuanceController::class, 'destroyReturn'])->name('.return.destroy');
    Route::get('/{id}', [GeneralIssuanceController::class, 'show'])->name('.show');
    Route::get('/{id}/edit', [GeneralIssuanceController::class, 'edit'])->name('.edit');
    Route::post('/{id}', [GeneralIssuanceController::class, 'update'])->name('.update');
    Route::get('/{id}/delete-check', [GeneralIssuanceController::class, 'deleteCheck'])->name('.deleteCheck');
    Route::delete('/{id}', [GeneralIssuanceController::class, 'destroy'])->name('.destroy');
    Route::get('/{id}/return', [GeneralIssuanceController::class, 'createReturn'])->name('.return.add');
    Route::post('/{id}/return', [GeneralIssuanceController::class, 'storeReturn'])->name('.return.store');
});
Route::get('/print/general-issuance/{id}', [GeneralIssuanceController::class, 'print'])->name('print.generalIssuance');
Route::get('/stock/material', [StockController::class, 'index'])->defaults('type', 'material')->name('stock.material');
Route::get('/stock/machine', [StockController::class, 'index'])->defaults('type', 'machine')->name('stock.machine');
// Stock batches (lots, order reservations)
Route::prefix('stock/batches')->group(function () {
    Route::get('/', [StockBatchController::class, 'index'])->name('batch.index');
    Route::get('/{id}', [StockBatchController::class, 'show'])->name('batch.show');
    Route::post('/{id}/reserve', [StockBatchController::class, 'reserve'])->name('batch.reserve');
    Route::post('/{id}/split', [StockBatchController::class, 'split'])->name('batch.split');
});
Route::get('/issue', [StockController::class, 'issue'])->name('issue');
Route::get('/reports/issuance', [StockController::class, 'dailyIssue'])->name('stock.daily');
Route::post('/reports/issuance', [StockController::class, 'dailyIssue'])->name('stock.filter');
Route::get('/reports/issuance/print', [StockController::class, 'printDailyIssue'])->name('stock.daily.print');
Route::get('/addIssue', [StockController::class, 'create'])->name('stock.add');
Route::get('/addGIssue', [StockController::class, 'gcreate'])->name('stock.gadd');
Route::post('/gissue', [StockController::class, 'gstore'])->name('stock.gstore');
Route::post('/issue', [StockController::class, 'store'])->name('stock.store');
Route::get('/issue/{id}', [StockController::class, 'show'])->name('stock.show');
Route::get('/editIssue/{id}', [StockController::class, 'edit'])->name('stock.edit');
Route::post('/issue/{id}', [StockController::class, 'update'])->name('stock.update');
// Delete an issuance, receiving, machine material issuance or a whole PTC
Route::get('/stock-record/{id}/delete-check', [StockController::class, 'deleteCheck'])->name('stock.deleteCheck');
Route::delete('/stock-record/{id}', [StockController::class, 'destroy'])->name('stock.destroy');
Route::get('/ajaxPM', [StockController::class, 'ajaxPM'])->name('ajaxPM'); //Product Material
Route::get('/ajaxPT', [StockController::class, 'ajaxPT'])->name('ajaxPT'); //Product Type
Route::get('/ajaxPTStock', [StockController::class, 'ajaxPTStock'])->name('ajaxPTStock'); //Product Type with Stock
Route::get('/ajax/getAllProducts', [StockController::class, 'getAllProducts'])->name('ajax.getAllProducts'); //All Product Types
Route::get('/ajaxPC', [StockController::class, 'ajaxPC'])->name('ajaxPC'); //Product Cost
Route::get('/ajaxPS', [StockController::class, 'ajaxPS'])->name('ajaxPS'); //Product Stage
Route::get('/ajaxIG', [StockController::class, 'ajaxIG'])->name('ajaxIG'); //Issuance Group
Route::get('/ajaxMQty', [StockController::class, 'ajaxMQty'])->name('ajaxMQty'); //Material Qty
Route::get('/ajaxAMQty', [StockController::class, 'ajaxAMQty'])->name('ajaxAMQty'); //Article's MQty
Route::get('/ajaxATMQty', [StockController::class, 'ajaxATMQty'])->name('ajaxATMQty'); //AType MQty

// Machine Material Issuance
Route::get('/issueMM', [StockController::class, 'issue2'])->name('missue');
Route::get('/addIMM', [StockController::class, 'create2'])->name('mstock.add');
Route::get('/issueMM/{id}', [StockController::class, 'show2'])->name('mstock.show');
Route::get('/editIMM/{id}', [StockController::class, 'edit2'])->name('mstock.edit');
Route::get('/issueMM/print/{id}', [StockController::class, 'printMachineIssuance'])->name('missue.print');

// PTC (Process Travel Card)
Route::get('/ptc', [StockController::class, 'ptcList'])->name('ptc');
Route::get('/ptc/create', [StockController::class, 'ptcCreate'])->name('ptc.create');
Route::post('/ptc/store', [StockController::class, 'ptcStore'])->name('ptc.store');
Route::get('/ptc/{id}', [StockController::class, 'ptcShow'])->name('ptc.show');
Route::get('/ptc/{id}/print', [StockController::class, 'printPTC'])->name('ptc.print');
Route::get('/ptc/{id}/movement/{movementId}/print', [StockController::class, 'printPtcMovement'])->name('ptc.movement.print');
Route::get('/ptc/{id}/edit', [StockController::class, 'ptcEdit'])->name('ptc.edit');
Route::put('/ptc/{id}', [StockController::class, 'ptcUpdate'])->name('ptc.update');
// PTC Issuance (separate page)
Route::get('/ptc/{id}/issue', [StockController::class, 'ptcIssueForm'])->name('ptc.issue.form');
Route::post('/ptc/{id}/issue', [StockController::class, 'ptcIssueStore'])->name('ptc.issue.store');
Route::get('/ptc/{id}/issue/{issuanceId}/edit', [StockController::class, 'ptcIssueEdit'])->name('ptc.issue.edit');
Route::put('/ptc/{id}/issue/{issuanceId}', [StockController::class, 'ptcIssueUpdate'])->name('ptc.issue.update');
// PTC Receiving (separate page)
Route::get('/ptc/{id}/receive', [StockController::class, 'ptcReceiveForm'])->name('ptc.receive.form');
Route::get('/ptc/{id}/receive/{issuanceId}', [StockController::class, 'ptcReceiveFromIssuance'])->name('ptc.receive.issuance');
Route::post('/ptc/{id}/receive', [StockController::class, 'ptcReceiveStore'])->name('ptc.receive.store');
// PTC Stage Advancement (manual)
Route::post('/ptc/{id}/next-stage', [StockController::class, 'ptcNextStage'])->name('ptc.next.stage');
Route::post('/ptc/{id}/close', [StockController::class, 'ptcClose'])->name('ptc.close');
// PTC virtual stock: release to general stock
Route::post('/ptc/{id}/release', [StockController::class, 'ptcRelease'])->name('ptc.release');
// Legacy move stage route (kept for backward compatibility)
Route::get('/ptc/{id}/move', [StockController::class, 'ptcMoveStageForm'])->name('ptc.move.form');
Route::post('/ptc/{id}/move', [StockController::class, 'ptcMoveStage'])->name('ptc.move');
Route::get('/ajaxPtcProducts', [StockController::class, 'ajaxPtcProducts'])->name('ajaxPtcProducts');
Route::get('/ajaxPtcStages', [StockController::class, 'ajaxPtcStages'])->name('ajaxPtcStages');

// Receive Issuance
Route::get('/receiveIssue', [StockController::class, 'rIssue'])->name('receiveIssue');
Route::get('/reports/receiving', [StockController::class, 'dailyReceive'])->name('rstock.daily');
Route::post('/reports/receiving', [StockController::class, 'dailyReceive'])->name('rstock.filter');
Route::get('/reports/receiving/print', [StockController::class, 'printDailyReceive'])->name('rstock.daily.print');
Route::get('/addReceiveIssue/{id}', [StockController::class, 'rCreate'])->name('rstock.add');
Route::post('/addReceiveIssue/{id}', [StockController::class, 'rCreate'])->name('rstock.add');
Route::get('/receiveIssue/{id}', [StockController::class, 'rShow'])->name('rstock.show');
Route::get('/editReceiveIssue/{id}', [StockController::class, 'rEdit'])->name('rstock.edit');

// Wages
Route::get('/wages', [StockController::class, 'wages'])->name('wages');
Route::get('/wages/{id}', [StockController::class, 'wShow'])->name('wages.show');
Route::post('/wages/{id}', [StockController::class, 'wShow'])->name('wages.filter');

// Product Costing
Route::get('/productCost', [ProductCostController::class, 'index'])->name('productCost');
Route::get('/addProductCost', [ProductCostController::class, 'create'])->name('productCost.add');
Route::post('/productCost', [ProductCostController::class, 'store'])->name('productCost.store');
Route::get('/productCost/{id}', [ProductCostController::class, 'show'])->name('productCost.show');
Route::get('/productCost/print/{id}', [ProductCostController::class, 'printProductCost'])->name('productCost.print');
Route::get('/editProductCost/{id}', [ProductCostController::class, 'edit'])->name('productCost.edit');
Route::post('/productCost/{id}', [ProductCostController::class, 'update'])->name('productCost.update');

// Transaction
Route::get('/transaction', [TransactionController::class, 'index'])->name('transaction');
Route::post('/transaction/filter', [TransactionController::class, 'index'])->name('transaction.filter');
Route::get('/ajaxBank', [TransactionController::class, 'ajaxBank'])->name('ajaxBank'); //Bank Account
Route::get('/ajaxBalance', [TransactionController::class, 'ajaxBalance'])->name('ajaxBalance'); //Balance
Route::post('/transaction', [TransactionController::class, 'store'])->name('transaction.store');
Route::get('/transaction/{id}', [TransactionController::class, 'show'])->name('transaction.show');
Route::post('/transaction/{id}', [TransactionController::class, 'update'])->name('transaction.update');
Route::get('/transaction/{id}/delete-check', [TransactionController::class, 'deleteCheck'])->name('transaction.deleteCheck');
Route::delete('/transaction/{id}', [TransactionController::class, 'destroy'])->name('transaction.destroy');
// Transaction Employee
Route::get('/ePayment', [TransactionController::class, 'ePayment'])->name('ePayment');
Route::post('/ePayment', [TransactionController::class, 'ePayment'])->name('ePayment.filter');
Route::get('/addEPayment', [TransactionController::class, 'createEPayment'])->name('transaction.addEPayment');
Route::get('/ePayment/{id}', [TransactionController::class, 'showEPayment'])->name('transaction.showEPayment');
Route::get('/editEPayment/{id}', [TransactionController::class, 'editEPayment'])->name('transaction.editEPayment');
// Transaction Vendor
Route::get('/vPayment', [TransactionController::class, 'vPayment'])->name('vPayment');
Route::post('/vPayment', [TransactionController::class, 'vPayment'])->name('vPayment.filter');
Route::get('/cPayment', [TransactionController::class, 'cPayment'])->name('cPayment');
Route::post('/cPayment', [TransactionController::class, 'cPayment'])->name('cPayment.filter');
Route::get('/ajaxPurchase', [TransactionController::class, 'ajaxPurchase'])->name('ajaxPurchase'); //Purchases
Route::get('/ajaxPayee', [TransactionController::class, 'ajaxPayee'])->name('ajaxPayee'); //Payees for Journal Voucher
Route::get('/ajaxLoan', [TransactionController::class, 'ajaxLoan'])->name('ajaxLoan'); // outstanding loans of a party
Route::get('/vPayment/{id}', [TransactionController::class, 'showVPayment'])->name('transaction.showVPayment');
Route::get('/cPayment/{id}', [TransactionController::class, 'showCPayment'])->name('transaction.showCPayment');
Route::get('/addVPayment', [TransactionController::class, 'createVPayment'])->name('transaction.addVPayment');
Route::get('/addCPayment', [TransactionController::class, 'createCPayment'])->name('transaction.addCPayment');
Route::get('/editVPayment/{id}', [TransactionController::class, 'editVPayment'])->name('transaction.editVPayment');
Route::get('/editCPayment/{id}', [TransactionController::class, 'editCPayment'])->name('transaction.editCPayment');
// Transaction Expense
Route::get('/expense', [TransactionController::class, 'expense'])->name('expense');
Route::post('/expense', [TransactionController::class, 'expense'])->name('expense.filter');
Route::get('/addExpense', [TransactionController::class, 'createExpense'])->name('transaction.addExpense');
Route::get('/expense/{id}', [TransactionController::class, 'showExpense'])->name('transaction.showExpense');
Route::get('/editExpense/{id}', [TransactionController::class, 'editExpense'])->name('transaction.editExpense');
// Transaction Journal Voucher (stored as generalVoucher)
Route::get('/generalVoucher', [JournalVoucherController::class, 'index'])->name('generalVoucher');
Route::get('/addGeneralVoucher', [JournalVoucherController::class, 'create'])->name('transaction.addGeneralVoucher');
Route::post('/journalVoucher', [JournalVoucherController::class, 'store'])->name('journalVoucher.store');
Route::get('/journalVoucher/{id}', [JournalVoucherController::class, 'show'])->name('journalVoucher.show');
Route::get('/journalVoucher/{id}/edit', [JournalVoucherController::class, 'edit'])->name('journalVoucher.edit');
Route::post('/journalVoucher/{id}', [JournalVoucherController::class, 'update'])->name('journalVoucher.update');
Route::get('/journalVoucher/print/{id}', [JournalVoucherController::class, 'print'])->name('journalVoucher.print');
Route::get('/journalVoucher/{id}/delete-check', [JournalVoucherController::class, 'deleteCheck'])->name('journalVoucher.deleteCheck');
Route::delete('/journalVoucher/{id}', [JournalVoucherController::class, 'destroy'])->name('journalVoucher.destroy');
// One-line journal vouchers saved before 2026-12-18 (view / edit only)
Route::get('/generalVoucher/{id}', [TransactionController::class, 'showGeneralVoucher'])->name('transaction.showGeneralVoucher');
Route::get('/editGeneralVoucher/{id}', [TransactionController::class, 'editGeneralVoucher'])->name('transaction.editGeneralVoucher');
// Transaction Balance Adjustment
// Route::get('/brs', [TransactionController::class, 'brs'])->name('brs');
Route::get('/addBRS', [TransactionController::class, 'createBRS'])->name('transaction.addBRS');
Route::get('/BRS/{id}', [TransactionController::class, 'showBRS'])->name('transaction.showBRS');
Route::get('/editBRS/{id}', [TransactionController::class, 'editBRS'])->name('transaction.editBRS');
// Bank/Cash Transfer
Route::get('/addTransfer', [TransactionController::class, 'createTransfer'])->name('transaction.addTransfer');
Route::post('/transfer', [TransactionController::class, 'storeTransfer'])->name('transaction.storeTransfer');
Route::get('/transfer/{id}', [TransactionController::class, 'showTransfer'])->name('transaction.showTransfer');
Route::get('/editTransfer/{id}', [TransactionController::class, 'editTransfer'])->name('transaction.editTransfer');
Route::post('/transfer/{id}', [TransactionController::class, 'updateTransfer'])->name('transaction.updateTransfer');
// Bank Balance
Route::get('/bankBalance', [TransactionController::class, 'bankBalance'])->name('bankBalance');
Route::get('/bankBalance/{id}', [TransactionController::class, 'showBBalance'])->name('transaction.showBBalance');
Route::post('/bankBalance/{id}', [TransactionController::class, 'showBBalance'])->name('bankBalance.filter');
Route::get('/cashBalance', [TransactionController::class, 'cashBalance'])->name('cashBalance');
Route::post('/cashBalance', [TransactionController::class, 'cashBalance'])->name('cashBalance.filter');

// Order Payment
Route::get('/oPayment', [TransactionController::class, 'oPayment'])->name('oPayment');
Route::post('/oPayment', [TransactionController::class, 'oPayment'])->name('oPayment.filter');
Route::get('/ajaxOrder', [TransactionController::class, 'ajaxOrder'])->name('ajaxOrder'); //Dynamic Orders
Route::get('/addOPayment', [TransactionController::class, 'createOPayment'])->name('transaction.addOPayment');
Route::get('/oPayment/{id}', [TransactionController::class, 'showOPayment'])->name('transaction.showOPayment');
Route::get('/editOPayment/{id}', [TransactionController::class, 'editOPayment'])->name('transaction.editOPayment');

// Reports
Route::get('/reports/stock-requirements', [ReportController::class, 'productStockRequirements'])->name('reports.product.stock.requirements');
Route::get('/reports/product-stock-forecast', [ReportController::class, 'productStockLedger'])->name('reports.product.stock.ledger');
// Old report URLs (renamed 2026-11-22) keep working: redirect with the query string
foreach ([
    '/dailyIssue' => 'stock.daily',
    '/dailyIssue/print' => 'stock.daily.print',
    '/dailyReceive' => 'rstock.daily',
    '/dailyReceive/print' => 'rstock.daily.print',
    '/materialDetail' => 'material.detail',
    '/materialDetail/print' => 'material.detail.print',
    '/productLedger' => 'product.ledger',
    '/pLedger' => 'purchase.ledger',
    '/reports/product-stock-ledger' => 'reports.product.stock.ledger',
    '/reports/product-stock-requirements' => 'reports.product.stock.requirements',
] as $oldUrl => $routeName) {
    Route::get($oldUrl, fn (\Illuminate\Http\Request $request) => redirect()->route($routeName, $request->query(), 301));
}

// Standard Print Routes
Route::get('/order/print/{id}', [OrderController::class, 'printOrder'])->name('order.print');
Route::get('/order/production/{id}', [OrderController::class, 'printProduction'])->name('order.production');
Route::get('/order/proforma/{id}', [OrderController::class, 'printProforma'])->name('order.proforma');
Route::get('/order/proforma/{id}/excel', [OrderController::class, 'exportProforma'])->name('order.proforma.excel');
Route::get('/payment/print/{id}', [TransactionController::class, 'printPayment'])->name('payment.print');
Route::get('/delivery/print/{id}', [DeliveryController::class, 'printDelivery'])->name('delivery.print');
Route::get('/delivery/commercial/{id}', [DeliveryController::class, 'printCommercial'])->name('delivery.commercial');
Route::get('/delivery/commercial/{id}/excel', [DeliveryController::class, 'exportCommercial'])->name('delivery.commercial.excel');
Route::get('/product/print/{id}', [ProductController::class, 'printProduct'])->name('product.print');
Route::get('/issuance/print/{id}', [StockController::class, 'printIssuance'])->name('issuance.print');
Route::get('/receive-issuance/print/{id}', [StockController::class, 'printReceiveIssuance'])->name('receive-issuance.print');
Route::get('/purchase/print/{id}', [PurchaseController::class, 'printPurchase'])->name('purchase.print');
Route::get('/receive/print/{id}', [ReceiveController::class, 'printReceive'])->name('receive.print');
Route::get('/return/print/{id}', [ReturnController::class, 'printReturn'])->name('return.print');
Route::get('/mprocess/print/{id}', [MProcessController::class, 'printMProcess'])->name('mprocess.print');
Route::get('/igroup/print/{id}', [IGroupController::class, 'printIGroup'])->name('igroup.print');
Route::get('/machine/print/{id}', [MachineController::class, 'printMachine'])->name('machine.print');
Route::get('/customer/print/{id}', [CustomerController::class, 'printCustomer'])->name('customer.print');
Route::get('/employee/print/{id}', [EmployeeController::class, 'printEmployee'])->name('employee.print');
Route::get('/vendor/print/{id}', [VendorController::class, 'printVendor'])->name('vendor.print');
Route::get('/print/party-prices/{partyType}/{partyId}', [PartyPriceController::class, 'print'])
    ->whereIn('partyType', ['vendor', 'customer'])->whereNumber('partyId')->name('partyPrice.print');
Route::get('/contractor/print/{id}', [VendorController::class, 'printContractor'])->name('contractor.print');
Route::get('/material/print/{id}', [MaterialController::class, 'printMaterial'])->name('material.print');
Route::get('/productMaterial/print/{id}', [ProductMaterialController::class, 'printProductMaterial'])->name('productMaterial.print');
Route::get('/stock/print', [StockController::class, 'printStock'])->name('stock.print');
Route::get('/cLedger/print/{id}', [CustomerController::class, 'printCustomerLedger'])->name('customer.ledger.print');
Route::get('/eLedger/print/{id}', [EmployeeController::class, 'printEmployeeLedger'])->name('employee.ledger.print');
Route::get('/eLedger/{id}/wages/{stockId}/print', [EmployeeController::class, 'printWages'])->name('employee.wages.print');
Route::get('/vLedger/print/{id}', [VendorController::class, 'printVendorLedger'])->name('vendor.ledger.print');
Route::get('/vLedger/{id}/wages/{stockId}/print', [VendorController::class, 'printWages'])->name('vendor.wages.print');
Route::get('/expense/print/{id}', [TransactionController::class, 'printExpense'])->name('expense.print');
Route::get('/brs/print/{id}', [TransactionController::class, 'printBRS'])->name('brs.print');
Route::get('/transfer/print/{id}', [TransactionController::class, 'printTransfer'])->name('transfer.print');

// Bank
Route::get('/bank', [BankController::class, 'index'])->name('bank');
Route::get('/addBank', [BankController::class, 'create'])->name('bank.add');
Route::post('/bank', [BankController::class, 'store'])->name('bank.store');
Route::post('/bank/{id}', [BankController::class, 'update'])->name('bank.update');
Route::get('/bank/{id}/delete-check', [BankController::class, 'deleteCheck'])->name('bank.deleteCheck');
Route::delete('/bank/{id}', [BankController::class, 'destroy'])->name('bank.destroy');

// Delivery Returns
Route::get('/delivery-return', [DeliveryReturnController::class, 'index'])->name('delivery-return');
Route::get('/delivery-return/create/{delivery_id}', [DeliveryReturnController::class, 'create'])->name('delivery-return.create');
Route::post('/delivery-return', [DeliveryReturnController::class, 'store'])->name('delivery-return.store');
Route::get('/delivery-return/{id}', [DeliveryReturnController::class, 'show'])->name('delivery-return.show');
Route::get('/delivery-return/{id}/edit', [DeliveryReturnController::class, 'edit'])->name('delivery-return.edit');
Route::post('/delivery-return/{id}', [DeliveryReturnController::class, 'update'])->name('delivery-return.update');
Route::get('/delivery-return/{id}/delete-check', [DeliveryReturnController::class, 'deleteCheck'])->name('delivery-return.deleteCheck');
Route::delete('/delivery-return/{id}', [DeliveryReturnController::class, 'destroy'])->name('delivery-return.destroy');
Route::get('/delivery-return/print/{id}', [DeliveryReturnController::class, 'printDeliveryReturn'])->name('delivery-return.print');

// Assets and Liabilities (same screens: AssetEntryController). The ledger of one name is ?name=...
Route::get('/asset', [AssetController::class, 'index'])->name('asset');
Route::get('/addAsset', [AssetController::class, 'create'])->name('asset.add');
Route::post('/asset', [AssetController::class, 'store'])->name('asset.store');
Route::get('/asset/ledger', [AssetController::class, 'show'])->name('asset.show');
Route::get('/asset/print', [AssetController::class, 'printLedger'])->name('asset.print'); // ?name= one ledger, none = all
Route::get('/asset/{id}/print', [AssetController::class, 'printEntry'])->name('asset.entry.print');
Route::get('/asset/transaction/{transactionId}', [AssetController::class, 'entry'])->name('asset.entry');
Route::get('/editAsset/{id}', [AssetController::class, 'edit'])->name('asset.edit');
Route::post('/asset/{id}', [AssetController::class, 'update'])->name('asset.update');
Route::get('/asset/{id}/delete-check', [AssetController::class, 'deleteCheck'])->name('asset.deleteCheck');
Route::delete('/asset/{id}', [AssetController::class, 'destroy'])->name('asset.destroy');
Route::get('/liability', [LiabilityController::class, 'index'])->name('liability');
Route::get('/addLiability', [LiabilityController::class, 'create'])->name('liability.add');
Route::post('/liability', [LiabilityController::class, 'store'])->name('liability.store');
Route::get('/liability/ledger', [LiabilityController::class, 'show'])->name('liability.show');
Route::get('/liability/print', [LiabilityController::class, 'printLedger'])->name('liability.print'); // ?name= one ledger, none = all
Route::get('/liability/{id}/print', [LiabilityController::class, 'printEntry'])->name('liability.entry.print');
Route::get('/liability/transaction/{transactionId}', [LiabilityController::class, 'entry'])->name('liability.entry');
Route::get('/editLiability/{id}', [LiabilityController::class, 'edit'])->name('liability.edit');
Route::post('/liability/{id}', [LiabilityController::class, 'update'])->name('liability.update');
Route::get('/liability/{id}/delete-check', [LiabilityController::class, 'deleteCheck'])->name('liability.deleteCheck');
Route::delete('/liability/{id}', [LiabilityController::class, 'destroy'])->name('liability.destroy');

// Activity Log (Settings): who created / changed / deleted what. Read only
Route::get('/activity-log', [ActivityLogController::class, 'index'])->name('activityLog.index');
Route::get('/activity-log/{id}', [ActivityLogController::class, 'show'])->whereNumber('id')->name('activityLog.show');

// Company
Route::get('/company/data', [CompanyController::class, 'getCompanyData'])->name('company.data');
Route::get('/company', [CompanyController::class, 'index'])->name('company');
Route::get('/addCompany', [CompanyController::class, 'create'])->name('company.add');
Route::post('/company', [CompanyController::class, 'store'])->name('company.store');
Route::get('/company/{company}', [CompanyController::class, 'show'])->name('company.show');
Route::get('/editCompany/{company}', [CompanyController::class, 'edit'])->name('company.edit');
Route::post('/company/{company}', [CompanyController::class, 'update'])->name('company.update');
