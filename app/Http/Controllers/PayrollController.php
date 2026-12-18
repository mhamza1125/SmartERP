<?php

namespace App\Http\Controllers;

use App\Http\Requests\PayrollRequest;
use App\Models\User;
use App\Repositories\BankRepository;
use App\Repositories\PayrollRepository;
use App\Repositories\TransactionRepository;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Monthly payroll: attendance-based salary, overtime, late deduction, temporary advance and
 * fixed-loan instalment per employee. Calculations and ledger posting live in PayrollRepository.
 */
class PayrollController extends Controller
{
    public function __construct(
        protected PayrollRepository $payrollRepository,
        protected TransactionRepository $transactionRepository,
        protected BankRepository $bankRepository
    ) {
        $this->middleware(['auth', 'all']);
    }

    /** Payroll months, newest first. */
    public function index()
    {
        $this->authorize('payroll_access', User::class);

        return view('payroll', [
            'payrollBatches' => $this->payrollRepository->all(),
        ]);
    }

    /** New payroll sheet for a month (a month that already has one opens its edit sheet). */
    public function create(Request $request)
    {
        $this->authorize('payroll_create', User::class);

        $month = $this->monthOrNull($request->query('month', Carbon::now()->format('Y-m'))) ?? Carbon::now()->format('Y-m');
        if ($this->payrollRepository->get($month)) {
            return redirect()->route('payroll.pay', $month)
                ->with('warning', 'Payroll for '.$this->monthLabel($month).' has already been started. Employees already paid are locked; tick the remaining ones to pay them.');
        }

        return view('addPayroll', $this->sheetView($month, 'create'));
    }

    public function store(PayrollRequest $request)
    {
        $this->authorize('payroll_create', User::class);
        $data = $request->payroll();
        if ($this->payrollRepository->get($data['month'])) {
            // Create never replaces a saved month (that is Edit); pay the rest on the Pay Remaining sheet
            return redirect()->route('payroll.pay', $data['month'])
                ->with('warning', 'Payroll for '.$this->monthLabel($data['month']).' has already been started. Nothing was saved: tick the employees still to be paid below.');
        }
        $this->payrollRepository->create($data);

        return redirect()->route('payroll.info', $data['month'])
            ->with('success', 'Payroll for '.$this->monthLabel($data['month']).' processed: '.count($data['employees']).' employee(s).');
    }

    /** Edit sheet of a month's payroll (also opens months processed before breakdowns existed). */
    public function edit($month)
    {
        $this->authorize('payroll_edit', User::class);
        if (! $this->monthOrNull($month)) {
            return redirect()->route('payroll.index')->with('error', 'Invalid month format');
        }

        return view('addPayroll', $this->sheetView($month, 'edit'));
    }

    /**
     * Pay Remaining sheet: a started month's payroll with the employees already paid locked
     * (read-only) and the others to tick and pay. Needs only the create permission: lines already
     * paid are never changed here (changing them is Edit).
     */
    public function pay($month)
    {
        $this->authorize('payroll_create', User::class);
        if (! $this->monthOrNull($month)) {
            return redirect()->route('payroll.index')->with('error', 'Invalid month format');
        }
        if (! $this->payrollRepository->get($month)) {
            return redirect()->route('payroll.create', ['month' => $month]);
        }

        return view('addPayroll', $this->sheetView($month, 'pay'));
    }

    /** Pays the ticked employees of a started month; the lines already paid stay as they are. */
    public function payStore(PayrollRequest $request, $month)
    {
        $this->authorize('payroll_create', User::class);
        if (! $this->monthOrNull($month) || ! $this->payrollRepository->get($month)) {
            return redirect()->route('payroll.index')->with('error', 'No payroll started for this month.');
        }
        $data = $request->payroll();
        $this->payrollRepository->pay($month, $data);

        return redirect()->route('payroll.info', $month)
            ->with('success', 'Salary paid for '.$this->monthLabel($month).': '.count($data['employees']).' more employee(s).');
    }

    public function update(PayrollRequest $request, $month)
    {
        $this->authorize('payroll_edit', User::class);
        if (! $this->monthOrNull($month)) {
            return redirect()->route('payroll.index')->with('error', 'Invalid month format');
        }
        $data = $request->payroll();
        // The sheet's Month can be changed: the payroll then moves to that month
        $this->payrollRepository->update($month, $data);
        $moved = $data['month'] !== $month ? ' (moved from '.$this->monthLabel($month).')' : '';

        return redirect()->route('payroll.info', $data['month'])
            ->with('success', 'Payroll for '.$this->monthLabel($data['month']).' updated'.$moved.': '.count($data['employees']).' employee(s).');
    }

    /** Saved payroll of a month with every employee's breakdown. */
    public function info($month)
    {
        $this->authorize('payroll_show', User::class);
        $payroll = $this->monthOrNull($month) ? $this->payrollRepository->get($month) : null;
        if (! $payroll) {
            return redirect()->route('payroll.edit', $month)
                ->with('warning', 'This month has no salary breakdown yet. Save it once to record working days, overtime and advances.');
        }

        $items = $this->payrollRepository->items($month);

        return view('payrollInfo', [
            'payroll' => $payroll,
            'items' => $items,
            'accountName' => $this->accountName($payroll->bank_id),
            // Employees paid on the Pay Remaining sheet may be paid from another account
            'accountNames' => $items->pluck('paid_bank_id')->filter(fn ($id) => $id !== null)->unique()
                ->mapWithKeys(fn ($id) => [(int) $id => $this->accountName($id)])->all(),
        ]);
    }

    /** Printed payroll sheet of a month. */
    public function printMonth($month)
    {
        $this->authorize('payroll_show', User::class);
        $payroll = $this->monthOrNull($month) ? $this->payrollRepository->get($month) : null;
        if (! $payroll) {
            return redirect()->route('payroll.index')->with('error', 'No payroll breakdown saved for this month.');
        }

        return view('print.payroll', [
            'payroll' => $payroll,
            'items' => $this->payrollRepository->items($month),
            'accountName' => $this->accountName($payroll->bank_id),
        ]);
    }

    /** Printed salary slip of one employee. */
    public function printSlip($payrollItemId)
    {
        $this->authorize('payroll_show', User::class);
        $item = $this->payrollRepository->item((int) $payrollItemId);
        if (! $item) {
            return redirect()->route('payroll.index')->with('error', 'Salary record not found.');
        }

        return view('print.payroll-slip', [
            'item' => $item,
            'accountName' => $this->accountName($item->bank_id),
        ]);
    }

    /** Every salary slip of a month in one print (the same slip template, two per A4 sheet). */
    public function printSlips($month)
    {
        $this->authorize('payroll_show', User::class);
        $items = $this->monthOrNull($month) ? $this->payrollRepository->items($month) : collect();
        if ($items->isEmpty()) {
            return redirect()->route('payroll.index')->with('error', 'No salary records saved for this month.');
        }

        $sheets = $items->map(function ($row) {
            $item = $this->payrollRepository->item((int) $row->payroll_item_id);

            return view('print.payroll-slip', [
                'item' => $item,
                'accountName' => $this->accountName($item->bank_id),
                'sheetOnly' => true,
            ])->render();
        });

        return view('print.voucher-batch', ['sheets' => $sheets, 'batchTitle' => 'Salary_Slips_'.$month]);
    }

    /**
     * Payment voucher of every employee's salary payment of a month in one print: the same
     * voucher template and data as Transactions / Cash Book / Bank Ledger (print.payment).
     */
    public function printVouchers($month)
    {
        $this->authorize('payroll_show', User::class);
        $transactionIds = ($this->monthOrNull($month) ? $this->payrollRepository->items($month) : collect())
            ->pluck('salary_transaction_id')->filter()->values();
        if ($transactionIds->isEmpty()) {
            return redirect()->route('payroll.index')->with('error', 'No salary payments saved for this month.');
        }

        $info = $this->transactionRepository->describe($transactionIds);
        $sheets = $transactionIds->map(fn ($id) => view('print.payment', [
            'transaction' => $payment = $this->transactionRepository->getEPayment($id),
            'voucherNumber' => voucherNo($id, $payment->transaction_date ?? null),
            'info' => $info->get($id),
            'sheetOnly' => true,
        ])->render());

        return view('print.voucher-batch', ['sheets' => $sheets, 'batchTitle' => 'Payment_Vouchers_'.$month]);
    }

    /** Balance of a bank (or cash, id 0), for the "insufficient balance" check before saving. */
    public function getBankBalance($bankId)
    {
        $this->authorizeAny([['payroll_create', User::class], ['payroll_edit', User::class]]);
        if ((string) $bankId === '0') {
            $balance = $this->transactionRepository->cashBalance();
        } else {
            $bankData = $this->transactionRepository->bankBalance2($bankId);
            $balance = ($bankData->tdebit ?? 0) - ($bankData->tcredit ?? 0);
        }

        return response()->json(['balance' => $balance]);
    }

    /** @param  string  $mode  create | edit | pay (Pay Remaining: paid lines locked) */
    private function sheetView(string $month, string $mode): array
    {
        $sheet = $this->payrollRepository->sheet($month);
        // Months offered on the sheet: October 2026 to December 2028 (user request 2026-11-19).
        // A payroll saved for another month still shows its own month (see addPayroll).
        $monthOptions = [];
        $last = Carbon::create(2028, 12, 1);
        for ($date = Carbon::create(2026, 10, 1); $date->lte($last); $date->addMonth()) {
            $monthOptions[$date->format('Y-m')] = $date->format('F Y');
        }

        return [
            'mode' => $mode,
            'editing' => $mode === 'edit',
            'selectedMonth' => $month,
            'monthOptions' => $monthOptions,
            'payroll' => $sheet['payroll'],
            'period' => $sheet['period'],
            'rows' => $sheet['rows'],
            'attendance' => $sheet['attendance'],
            'holidays' => $sheet['holidays'],
            'bank' => $this->bankRepository->self(),
        ];
    }

    private function accountName($bankId): string
    {
        if ((int) $bankId === 0) {
            return 'Cash';
        }
        $bank = $this->bankRepository->printDetails($bankId);

        return $bank ? trim(($bank['bank_name'] ? $bank['bank_name'].' - ' : '').$bank['account_title'].' ('.$bank['account'].')') : 'N/A';
    }

    private function monthOrNull($month): ?string
    {
        return is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : null;
    }

    private function monthLabel(string $month): string
    {
        return Carbon::createFromFormat('Y-m', $month)->format('F Y');
    }

    /** What deleting a month's payroll would affect (JSON for the delete button). */
    public function deleteCheck(string $month)
    {
        $this->authorize('payroll_delete', User::class);

        return $this->deletionCheckResponse($this->payrollRepository->deletionImpact($month));
    }

    /** Deletes a month's payroll with the transactions it posted. */
    public function destroy(string $month)
    {
        $this->authorize('payroll_delete', User::class);

        return $this->runDeletion(
            $this->payrollRepository->deletionImpact($month),
            fn () => $this->payrollRepository->delete($month),
            route('payroll.index')
        );
    }
}
