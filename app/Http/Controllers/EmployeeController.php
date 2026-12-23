<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Transaction;
use Illuminate\Http\Request;
use App\Repositories\HeadRepository;
use App\Repositories\ImageRepository;
use App\Repositories\ProductCostRepository;
use App\Http\Requests\EmployeeRequest;
use App\Repositories\SalaryRepository;
use App\Repositories\EmployeeRepository;
use App\Repositories\TransactionRepository;

class EmployeeController extends Controller
{
    protected $headRepository;

    protected $salaryRepository;

    protected $imageRepository;

    protected $employeeRepository;

    protected $transactionRepository;

    public function __construct(
        HeadRepository $headRepository,
        SalaryRepository $salaryRepository,
        ImageRepository $imageRepository,
        EmployeeRepository $employeeRepository,
        TransactionRepository $transactionRepository,
    ) {
        $this->middleware(['auth', 'all']);
        $this->headRepository = $headRepository;
        $this->salaryRepository = $salaryRepository;
        $this->imageRepository = $imageRepository;
        $this->employeeRepository = $employeeRepository;
        $this->transactionRepository = $transactionRepository;
        // $this->authorizeResource(Employee::class, 'employee');
    }

    public function index()
    {
        $this->authorize('access', Employee::class);
        $employee = $this->employeeRepository->all();

        return view('employee', [
            'employee' => $employee,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Employee::class);
        $department = $this->headRepository->get('3');
        $employeeType = $this->headRepository->get('9');
        $city = $this->headRepository->get('8');
        $count = $this->employeeRepository->refNo();

        return view('addEmployee', [
            'department' => $department,
            'employeeType' => $employeeType,
            'city' => $city,
            'count' => $count,
        ]);
    }

    public function store(EmployeeRequest $request)
    {
        $this->authorize('create', Employee::class);
        $validatedData = $request->validated();

        // Process JSON array fields - filter out empty entries
        if ($request->has('children_details')) {
            $children = array_filter($request->input('children_details', []), function ($child) {
                return !empty($child['name']);
            });
            $validatedData['children_details'] = !empty($children) ? array_values($children) : null;
        }

        if ($request->has('education')) {
            $education = array_filter($request->input('education', []), function ($edu) {
                return !empty($edu['institution_name']);
            });
            $validatedData['education'] = !empty($education) ? array_values($education) : null;
        }

        if ($request->has('employment_history')) {
            $history = array_filter($request->input('employment_history', []), function ($emp) {
                return !empty($emp['company_name']);
            });
            $validatedData['employment_history'] = !empty($history) ? array_values($history) : null;
        }

        $getId = $this->employeeRepository->store($validatedData);
        $salary = ['employee_id' => $getId, 'amount' => $request->input('salary')];
        $this->salaryRepository->store($salary);
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'employee', 'employees', $getId);
            }
        }
        if ($request->input('balance_type') == 'debit') {
            $debit = $request->input('credit');
            $request->merge(['debit' => $debit, 'credit' => null]);
        }
        $transaction = [
            'transaction_to' => 'employee',
            'transaction_type' => 'openingBalance',
            'bank_id' => '0',
            'payee_id' => $getId,
            'debit' => $request->input('debit') ?? null,
            'credit' => $request->input('credit') ?? null,
            'transaction_date' => date('Y-m-d'),
            'payee_bank_id' => '0',
        ];
        $this->transactionRepository->store($transaction);

        return redirect()->route('employee.show', $getId)->with('success', 'Record Inserted Successfully');
    }

    public function show($id, ProductCostRepository $productCostRepository)
    {
        $this->authorize('show', Employee::class);
        $employee = $this->employeeRepository->get($id);
        $image = $this->imageRepository->image('employees', $id);

        return view('employeeInfo', [
            'employee' => $employee,
            'image' => $image,
            // Own product wages vs the general wage, and when / how much they changed
            'personWages' => $productCostRepository->personWages('employee', (int) $id),
            'personWageHistory' => $productCostRepository->wageHistory('employee', (int) $id),
        ]);
    }

    /**
     * Print employee information
     */
    public function printEmployee($id)
    {
        $this->authorize('show', Employee::class);
        $employee = $this->employeeRepository->get($id);
        $image = $this->imageRepository->image('employees', $id);

        return view('print.employee', [
            'employee' => $employee,
            'image' => $image,
        ]);
    }

    /**
     * Print employee ledger
     */
    public function printEmployeeLedger(Request $request, $id)
    {
        $this->authorize('show', Employee::class);
        $this->authorize('show', Transaction::class);
        $employee = $this->employeeRepository->get($id);
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        ['detail' => $detail, 'oBalance' => $oBalance, 'balance' => $balance] = $this->ledger($id, $dfrom, $dto);
        $cBalance = 0;

        return view('print.employee-ledger', [
            // A readable description per row (the printed ledger cannot be clicked)
            'notes' => $this->transactionRepository->ledgerDescriptions($detail),
            'employee' => $employee,
            'detail' => $detail,
            'balance' => $balance,
            'oBalance' => $oBalance,
            'cBalance' => $cBalance,
            'dfrom' => $dfrom,
            'dto' => $dto,
        ]);
    }

    public function detail(Request $request, $id)
    {
        $this->authorize('show', Employee::class);
        $this->authorize('show', Transaction::class);
        $employee = $this->employeeRepository->get($id);
        $dfrom = $request->input('dfrom');
        $dto = $request->input('dto');
        ['detail' => $detail, 'oBalance' => $oBalance, 'balance' => $balance] = $this->ledger($id, $dfrom, $dto);
        $cBalance = 0;

        return view('employeeDetail', [
            // Same readable description per row as the printed ledger
            'notes' => $this->transactionRepository->ledgerDescriptions($detail),
            'employee' => $employee,
            'detail' => $detail,
            'balance' => $balance,
            'oBalance' => $oBalance,
            'cBalance' => $cBalance,
            'dfrom' => $dfrom,
            'dto' => $dto,
        ]);
    }

    /**
     * The employee ledger, the same for the screen and the print: transactions, wages earned
     * (work receipts) and, for each salary paid, the salary owed for that month (2026-12-23,
     * owner: salary is paid in full for what is owed, no advance in it, so it must leave the
     * balance as it was). Balance > 0 = we owe the employee.
     *
     * @return array{detail: \Illuminate\Support\Collection, oBalance: float, balance: float}
     */
    private function ledger($id, $dfrom, $dto): array
    {
        $oBalance = 0.0;
        if (! empty($dfrom) && ! empty($dto)) {
            $all = $this->transactionRepository->eDetailFilter($id, $dfrom, $dto);
            $detail = $all['transactions'];
            // Wages earned before the period are owed too (they were left out of the opening balance)
            $oBalance = (float) $all['opening_balance']
                + (float) $this->getEmployeeWages($id, null, null, $dfrom)->sum('debit');
        } else {
            $detail = $this->transactionRepository->eDetail($id);
        }

        $rows = collect();
        foreach ($detail as $row) {
            if ($row->transaction_type !== 'salary') {
                $rows->push($row);

                continue;
            }
            // Older salary entries may hold the amount in debit; it is always money paid out
            $amount = (float) $row->credit > 0 ? (float) $row->credit : (float) $row->debit;
            $rows->push((object) [
                'transaction_id' => null,
                'transaction_type' => 'salaryDue',
                'transaction_date' => $row->transaction_date,
                'created_at' => $row->created_at,
                'timestamp' => $row->timestamp ?? $row->created_at,
                'debit' => $amount,
                'credit' => null,
                'description' => 'Salary owed · '.($row->description ?: 'Monthly Salary'),
                'reference' => voucherNo($row->transaction_id, $row->transaction_date, 'TXN'),
            ]);
            $paid = clone $row;
            $paid->credit = $amount;
            $paid->debit = 0;
            $rows->push($paid);
        }

        $detail = $this->mergeWagesWithTransactions($rows, $this->getEmployeeWages($id, $dfrom, $dto));

        return [
            'detail' => $detail,
            'oBalance' => $oBalance,
            'balance' => $oBalance + (float) $detail->sum('debit') - (float) $detail->sum('credit'),
        ];
    }

    /** Print the wages of one work receipt: the same row and lines as the ledger's Info popup. */
    public function printWages(Request $request, $id, $stockId)
    {
        $this->authorize('show', Employee::class);
        $this->authorize('show', Transaction::class);
        $employee = $this->employeeRepository->get($id);
        $wages = $this->getEmployeeWages($id, $request->input('dfrom'), $request->input('dto'))->firstWhere('stock_id', (int) $stockId);
        abort_unless($wages, 404);

        return view('print.wages', [
            'wages' => $wages,
            'partyLabel' => 'Employee',
            'party' => $employee['employee_no'].' - '.$employee['name'],
        ]);
    }

    /**
     * Get wages data for an employee
     */
    private function getEmployeeWages($employeeId, $dfrom = null, $dto = null, $before = null)
    {
        $query = \DB::table('stocks')
            ->join('stock_items', 'stocks.stock_id', '=', 'stock_items.stock_id')
            ->join('product_types', 'product_types.product_type_id', '=', 'stock_items.product_type_id')
            ->join('products', 'products.product_id', '=', 'product_types.product_id')
            ->join('heads as shead', 'shead.head_id', '=', 'product_types.size_id')
            ->join('heads as sthead', 'sthead.head_id', '=', 'stock_items.stage_id')
            ->where('stocks.employee_id', $employeeId)
            ->where('stocks.table_name', 'employee')
            ->where('stocks.stock_type', '1') // StockIN
            ->where(fn ($query) => \App\Models\StockItem::whereEarnsWages($query))
            ->select(
                'stocks.stock_id',
                'stocks.stock_no',
                'stocks.stock_date as transaction_date',
                'stocks.created_at',
                'stock_items.quantity',
                'stock_items.work_wages',
                'products.article_no',
                'shead.name as size_name',
                'sthead.name as stage_name'
            );

        if (!empty($dfrom) && !empty($dto)) {
            $query->whereBetween('stocks.stock_date', [$dfrom, $dto]);
        }
        if (!empty($before)) {
            $query->where('stocks.stock_date', '<', $before);
        }

        $wagesData = $query->orderBy('stocks.stock_date')->get();

        // Group wages by stock_no (receive/issuance number) and calculate totals
        $groupedWages = $wagesData->groupBy('stock_no')->map(function ($wageGroup, $stockNo) {
            $totalWages = 0;
            $wageDetails = [];
            $firstWage = $wageGroup->first();

            foreach ($wageGroup as $wage) {
                $workWages = explode('|', $wage->work_wages);
                $itemWages = 0;
                foreach ($workWages as $wageAmount) {
                    $itemWages += round((float) $wageAmount * (float) $wage->quantity, 2);
                }
                $totalWages += $itemWages;

                // Store individual wage details for modal display
                $wageDetails[] = [
                    'article_no' => $wage->article_no,
                    'size_name' => $wage->size_name,
                    'stage_name' => $wage->stage_name,
                    'quantity' => $wage->quantity,
                    'wages' => $itemWages,
                ];
            }

            return (object) [
                'transaction_id' => null,
                'transaction_type' => 'wages',
                'transaction_date' => $firstWage->transaction_date,
                'created_at' => $firstWage->created_at,
                'timestamp' => $firstWage->created_at,
                'debit' => $totalWages, // Total wages for this receive/issuance
                'credit' => null,
                'description' => "Wages for {$stockNo} (" . count($wageGroup) . " items)",
                'payee_id' => null,
                'bank_id' => null,
                'order_id' => null,
                // Additional fields for enhanced display
                'stock_id' => $firstWage->stock_id,
                'stock_no' => $stockNo,
                'wage_details' => $wageDetails, // For modal popup
                'item_count' => count($wageGroup),
            ];
        });

        return $groupedWages->values(); // Reset array keys
    }

    /**
     * Merge wages data with transaction data and sort chronologically
     */
    private function mergeWagesWithTransactions($transactions, $wages)
    {
        // Convert transactions to collection if it isn't already
        if (!$transactions instanceof \Illuminate\Support\Collection) {
            $transactions = collect($transactions);
        }

        // Merge and sort by timestamp/created_at
        $merged = $transactions->concat($wages)->sortBy(function ($item) {
            return $item->timestamp ?? $item->created_at;
        });

        return $merged;
    }

    public function edit(Employee $id)
    {
        $this->authorize('edit', Employee::class);
        $department = $this->headRepository->get('3');
        $employeeType = $this->headRepository->get('9');
        $city = $this->headRepository->get('8');

        // Fetch opening balance transaction
        $openingBalance = $this->transactionRepository->getOB($id->employee_id, 'employee');

        return view('editEmployee', [
            'employee' => $id,
            'department' => $department,
            'employeeType' => $employeeType,
            'city' => $city,
            'openingBalance' => $openingBalance,
        ]);
    }

    public function update(EmployeeRequest $request, $id)
    {
        $this->authorize('edit', Employee::class);
        $updateData = $request->validated();

        // Process JSON array fields - filter out empty entries
        if ($request->has('children_details')) {
            $children = array_filter($request->input('children_details', []), function ($child) {
                return !empty($child['name']);
            });
            $updateData['children_details'] = !empty($children) ? array_values($children) : null;
        }

        if ($request->has('education')) {
            $education = array_filter($request->input('education', []), function ($edu) {
                return !empty($edu['institution_name']);
            });
            $updateData['education'] = !empty($education) ? array_values($education) : null;
        }

        if ($request->has('employment_history')) {
            $history = array_filter($request->input('employment_history', []), function ($emp) {
                return !empty($emp['company_name']);
            });
            $updateData['employment_history'] = !empty($history) ? array_values($history) : null;
        }

        $getId = $this->employeeRepository->update($id, $updateData);
        $salary = ['employee_id' => $id, 'amount' => $request->input('salary')];
        $this->salaryRepository->update($id, $salary);
        if ($request->hasFile('image')) {
            foreach ($request->file('image') as $file) {
                $this->storeImage($file, 'employee', 'employees', $getId);
            }
        }
        if ($request->input('balance_type') == 'debit') {
            $debit = $request->input('credit');
            $request->merge(['debit' => $debit, 'credit' => null]);
        }
        $transaction = [
            'transaction_to' => 'employee',
            'transaction_type' => 'openingBalance',
            'bank_id' => '0',
            'payee_id' => $getId,
            'debit' => $request->input('debit') ?? null,
            'credit' => $request->input('credit') ?? null,
            'transaction_date' => date('Y-m-d'),
            'payee_bank_id' => '0',
        ];
        $this->transactionRepository->updateOB($getId, 'employee', $transaction);

        return redirect()->route('employee.show', $id)->with('success', 'Record Updated Successfully');
    }


    /**
     * What deleting this record would affect (JSON for the delete button's confirmation).
     */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Employee::class);

        return $this->deletionCheckResponse($this->employeeRepository->deletionImpact($id));
    }

    /**
     * Deletes the record (refused while other records depend on it; see deletionImpact()).
     */
    public function destroy($id)
    {
        $this->authorize('delete', Employee::class);

        return $this->runDeletion(
            $this->employeeRepository->deletionImpact($id),
            fn () => $this->employeeRepository->delete($id),
            route('employee')
        );
    }
}
