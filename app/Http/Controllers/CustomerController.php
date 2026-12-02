<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Transaction;
use Illuminate\Http\Request;
use App\Repositories\HeadRepository;
use App\Repositories\ImageRepository;
use App\Http\Requests\CustomerRequest;
use App\Repositories\CustomerRepository;
use App\Repositories\OrderItemRepository;
use App\Repositories\TransactionRepository;

class CustomerController extends Controller
{
    protected $headRepository;

    protected $imageRepository;

    protected $customerRepository;

    protected $transactionRepository;

    public function __construct(
        HeadRepository $headRepository,
        ImageRepository $imageRepository,
        CustomerRepository $customerRepository,
        TransactionRepository $transactionRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->headRepository = $headRepository;
        $this->imageRepository = $imageRepository;
        $this->customerRepository = $customerRepository;
        $this->transactionRepository = $transactionRepository;
    }

    public function index()
    {
        $this->authorize('access', Customer::class);
        $customer = $this->customerRepository->all();

        return view('customer', [
            'customer' => $customer,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Customer::class);
        $count = $this->customerRepository->refNo();
        $country = $this->headRepository->get('15');
        $currency = $this->headRepository->get('16');

        return view('addCustomer', [
            'count' => $count,
            'country' => $country,
            'currency' => $currency,
        ]);
    }

    public function store(CustomerRequest $request)
    {
        $this->authorize('create', Customer::class);
        $validatedData = $request->validated();
        $getId = $this->customerRepository->store($validatedData);
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'customer', 'customers', $getId);
            }
        }
        if ($request->input('balance_type') == 'debit') {
            $debit = $request->input('credit');
            $request->merge(['debit' => $debit, 'credit' => null]);
        }
        $transaction = [
            'transaction_to' => 'customer',
            'transaction_type' => 'openingBalance',
            'bank_id' => '0',
            'payee_id' => $getId,
            'debit' => $request->input('debit') ?? null,
            'credit' => $request->input('credit') ?? null,
            'transaction_date' => date('Y-m-d'),
            'payee_bank_id' => '0',
        ];
        $this->transactionRepository->store($transaction);

        return redirect()->route('customer.show', $getId)->with('success', 'Record Inserted Successfully');
    }
    
    public function show($id, OrderItemRepository $orderItemRepository)
    {
        $this->authorize('show', Customer::class);
        $customer = $this->customerRepository->get($id);
        $image = $this->imageRepository->image('customers', $id);
        $priceHistory = $orderItemRepository->customerPriceHistory($id);

        return view('customerInfo', [
            'customer' => $customer,
            'image' => $image,
            'priceHistory' => $priceHistory,
            'priceSummary' => $orderItemRepository->customerPriceSummary($priceHistory),
            // Saved selling prices + their changes (the order form shows them)
            'sellingPrices' => app(\App\Repositories\PartyPriceRepository::class)->partySection('customer', (int) $id),
        ]);
    }

    /**
     * Print customer information
     */
    public function printCustomer($id)
    {
        $this->authorize('show', Customer::class);
        $customer = $this->customerRepository->get($id);
        $image = $this->imageRepository->image('customers', $id);

        return view('print.customer', [
            'customer' => $customer,
            'image' => $image,
        ]);
    }

    public function detail(Request $request, $id)
    {
        $this->authorize('show', Customer::class);
        $this->authorize('show', Transaction::class);
        $customer = $this->customerRepository->get($id);
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $oBalance = 0; // Opening Balance
        $cBalance = 0; // Closing Balance
        if (! empty($dfrom) && ! empty($dto)) {
            $all = $this->transactionRepository->cDetailFilter($id, $dfrom, $dto);
            $detail = $all['transactions'];
            $oBalance = $all['opening_balance'];
            $cBalance = $all['closing_balance'];
        } else {
            $detail = $this->transactionRepository->cDetail($id);
        }

        // For customer ledger (receivable account):
        // - Deliveries are stored in debit (customer owes us)
        // - Payments are stored in debit (cash inflow to us)
        // - For order payments with cc_amount, use cc_amount instead of debit
        // - For general vouchers: debit vouchers increase receivable, credit vouchers decrease it
        // Balance = Total Deliveries - Total Payments + General Debit Vouchers - General Credit Vouchers
        $totalDeliveries = $detail->whereNotIn('transaction_type', ['orderPayment', 'generalVoucher'])->sum('debit');

        // For payments, use cc_amount if available (customer currency), otherwise use debit (PKR)
        $payments = $detail->where('transaction_type', 'orderPayment');
        $totalPayments = 0;
        foreach ($payments as $payment) {
            $totalPayments += !empty($payment->cc_amount) ? $payment->cc_amount : ($payment->debit ?? 0);
        }

        // For general vouchers, use cc_amount with strict NULL checks
        // If credit IS NULL: display and calculate in Credit column (customer credit)
        // If debit IS NULL: display and calculate in Debit column (customer charge)
        $generalVouchers = $detail->where('transaction_type', 'generalVoucher');
        $totalGeneralDebit = 0;
        $totalGeneralCredit = 0;
        foreach ($generalVouchers as $gv) {
            if (!empty($gv->cc_amount)) {
                if (is_null($gv->credit)) {
                    // Credit Voucher (credit IS NULL) - decreases receivable
                    $totalGeneralCredit += $gv->cc_amount;
                } else if (is_null($gv->debit)) {
                    // Debit Voucher (debit IS NULL) - increases receivable
                    $totalGeneralDebit += $gv->cc_amount;
                }
            }
        }

        $balance = $oBalance + $totalDeliveries - $totalPayments + $totalGeneralDebit - $totalGeneralCredit + $cBalance;

        // Get customer currency name
        $currencyName = null;
        if (isset($customer['currency_id']) && !empty($customer['currency_id'])) {
            $currency = $this->headRepository->getById($customer['currency_id']);
            if ($currency && isset($currency['name'])) {
                $currencyName = $currency['name'];
            }
        }

        return view('customerDetail', [
            // Same readable description per row as the printed ledger
            'notes' => $this->transactionRepository->ledgerDescriptions($detail),
            'customer' => $customer,
            'detail' => $detail,
            'balance' => $balance,
            'oBalance' => $oBalance,
            'cBalance' => $cBalance,
            'dfrom' => $dfrom,
            'dto' => $dto,
            'currencyName' => $currencyName,
        ]);
    }



    /**
     * Print customer ledger
     */
    public function printCustomerLedger(Request $request, $id)
    {
        $this->authorize('show', Customer::class);
        $this->authorize('show', Transaction::class);
        $customer = $this->customerRepository->get($id);
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        $oBalance = 0; // Opening Balance
        $cBalance = 0; // Closing Balance
        if (! empty($dfrom) && ! empty($dto)) {
            $all = $this->transactionRepository->cDetailFilter($id, $dfrom, $dto);
            $detail = $all['transactions'];
            $oBalance = $all['opening_balance'];
            $cBalance = $all['closing_balance'];
        } else {
            $detail = $this->transactionRepository->cDetail($id);
        }

        // For customer ledger (receivable account):
        // - Deliveries are stored in debit (customer owes us)
        // - Payments are stored in debit (cash inflow to us)
        // - For order payments with cc_amount, use cc_amount instead of debit
        // - For general vouchers: debit vouchers increase receivable, credit vouchers decrease it
        // Balance = Total Deliveries - Total Payments + General Debit Vouchers - General Credit Vouchers
        $totalDeliveries = $detail->whereNotIn('transaction_type', ['orderPayment', 'generalVoucher'])->sum('debit');

        // For payments, use cc_amount if available (customer currency), otherwise use debit (PKR)
        $payments = $detail->where('transaction_type', 'orderPayment');
        $totalPayments = 0;
        foreach ($payments as $payment) {
            $totalPayments += !empty($payment->cc_amount) ? $payment->cc_amount : ($payment->debit ?? 0);
        }

        // For general vouchers, use cc_amount with strict NULL checks
        // If credit IS NULL: display and calculate in Credit column (customer credit)
        // If debit IS NULL: display and calculate in Debit column (customer charge)
        $generalVouchers = $detail->where('transaction_type', 'generalVoucher');
        $totalGeneralDebit = 0;
        $totalGeneralCredit = 0;
        foreach ($generalVouchers as $gv) {
            if (!empty($gv->cc_amount)) {
                if (is_null($gv->credit)) {
                    // Credit Voucher (credit IS NULL) - decreases receivable
                    $totalGeneralCredit += $gv->cc_amount;
                } else if (is_null($gv->debit)) {
                    // Debit Voucher (debit IS NULL) - increases receivable
                    $totalGeneralDebit += $gv->cc_amount;
                }
            }
        }

        $balance = $oBalance + $totalDeliveries - $totalPayments + $totalGeneralDebit - $totalGeneralCredit + $cBalance;

        return view('print.customer-ledger', [
            // A readable description per row (the printed ledger cannot be clicked)
            'notes' => $this->transactionRepository->ledgerDescriptions($detail),
            'customer' => $customer,
            'detail' => $detail,
            'balance' => $balance,
            'oBalance' => $oBalance,
            'cBalance' => $cBalance,
            'dfrom' => $dfrom,
            'dto' => $dto,
        ]);
    }

    public function edit(Customer $id)
    {
        $this->authorize('edit', Customer::class);
        $country = $this->headRepository->get('15');
        $currency = $this->headRepository->get('16');

        // Fetch opening balance transaction
        $openingBalance = $this->transactionRepository->getOB($id->customer_id, 'customer');

        return view('editCustomer', [
            'customer' => $id,
            'country' => $country,
            'currency' => $currency,
            'openingBalance' => $openingBalance,
        ]);
    }

    public function update(Request $request, $id)
    {
        $this->authorize('edit', Customer::class);
        $request->validate(['credit' => 'nullable|numeric|decimal:0,2']); // opening balance
        $getId = $this->customerRepository->update($id, $request->input());
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'customer', 'customers', $getId);
            }
        }
        if ($request->input('balance_type') == 'debit') {
            $debit = $request->input('credit');
            $request->merge(['debit' => $debit, 'credit' => null]);
        }
        $transaction = [
            'transaction_to' => 'customer',
            'transaction_type' => 'openingBalance',
            'bank_id' => '0',
            'payee_id' => $getId,
            'debit' => $request->input('debit') ?? null,
            'credit' => $request->input('credit') ?? null,
            'transaction_date' => date('Y-m-d'),
            'payee_bank_id' => '0',
        ];
        $this->transactionRepository->updateOB($getId, 'customer', $transaction);

        return redirect()->route('customer.show', $id)->with('success', 'Record Updated Successfully');
    }


    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Customer::class);

        return $this->deletionCheckResponse($this->customerRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Customer::class);

        return $this->runDeletion(
            $this->customerRepository->deletionImpact($id),
            fn () => $this->customerRepository->delete($id),
            route('customer')
        );
    }
}
