<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaidWagesRequest;
use App\Models\Transaction;
use App\Repositories\EmployeeRepository;
use App\Repositories\TransactionRepository;
use App\Repositories\VendorRepository;

/** HR / Payroll > Paid Wages: the wages paid to employees and contractors (transactions of type "wages"). */
class PaidWagesController extends Controller
{
    public function __construct(
        private TransactionRepository $transactionRepository,
        private EmployeeRepository $employeeRepository,
        private VendorRepository $vendorRepository,
    ) {
        $this->middleware(['auth', 'all']);
    }

    public function index(PaidWagesRequest $request)
    {
        $this->authorize('access', Transaction::class);
        $filters = array_filter($request->validated(), fn ($value) => $value !== null && $value !== '');
        $payments = $this->transactionRepository->paidWages($filters)->withQueryString();

        return view('paidWages', [
            'payments' => $payments,
            'details' => $this->transactionRepository->describe($payments->pluck('transaction_id')),
            'total' => $this->transactionRepository->paidWagesTotal($filters),
            'filters' => $filters,
            'employees' => $this->employeeRepository->all(),
            'contractors' => $this->vendorRepository->worker(),
        ]);
    }
}
