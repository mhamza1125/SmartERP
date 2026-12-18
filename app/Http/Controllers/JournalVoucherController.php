<?php

namespace App\Http\Controllers;

use App\Exceptions\DocumentLockedException;
use App\Http\Requests\JournalVoucherRequest;
use App\Models\Transaction;
use App\Repositories\JournalVoucherRepository;
use App\Repositories\TransactionRepository;

/** Journal vouchers (two or more lines, debit = credit). Same permissions as Transactions. */
class JournalVoucherController extends Controller
{
    public function __construct(
        protected JournalVoucherRepository $journalVoucherRepository,
        protected TransactionRepository $transactionRepository,
    ) {
        $this->middleware(['auth', 'all']);
    }

    /** New vouchers plus the one-line vouchers saved before 2026-12-18. */
    public function index()
    {
        $this->authorize('access', Transaction::class);
        $vouchers = $this->journalVoucherRepository->all();
        $oneLine = $this->transactionRepository->generalVoucher();

        return view('generalVoucher', [
            'vouchers' => $vouchers,
            'lines' => $this->journalVoucherRepository->lines($vouchers->modelKeys())->groupBy('journal_voucher_id'),
            'transaction' => $oneLine,
            'details' => $this->transactionRepository->describe($oneLine->pluck('transaction_id')),
        ]);
    }

    public function create()
    {
        $this->authorize('create', Transaction::class);

        return view('addJournalVoucher', ['accounts' => $this->journalVoucherRepository->accounts()]);
    }

    public function store(JournalVoucherRequest $request)
    {
        $this->authorize('create', Transaction::class);
        $id = $this->journalVoucherRepository->store($request->validated());

        return redirect()->route('journalVoucher.show', $id)->with('success', 'Record Inserted Successfully');
    }

    public function show($id)
    {
        $this->authorize('show', Transaction::class);

        return view('journalVoucherInfo', [
            'voucher' => $this->journalVoucherRepository->get($id),
            'lines' => $this->journalVoucherRepository->lines((int) $id),
        ]);
    }

    public function edit($id)
    {
        $this->authorize('edit', Transaction::class);

        return view('editJournalVoucher', [
            'voucher' => $this->journalVoucherRepository->get($id),
            'lines' => $this->journalVoucherRepository->lines((int) $id),
            'accounts' => $this->journalVoucherRepository->accounts(),
        ]);
    }

    public function update(JournalVoucherRequest $request, $id)
    {
        $this->authorize('edit', Transaction::class);
        try {
            $this->journalVoucherRepository->update($id, $request->validated());
        } catch (DocumentLockedException $e) {
            return redirect()->back()->with('fails', $e->getMessage())->withInput();
        }

        return redirect()->route('journalVoucher.show', $id)->with('success', 'Record Updated Successfully');
    }

    public function print($id)
    {
        $this->authorize('show', Transaction::class);

        return view('print.journal-voucher', [
            'voucher' => $this->journalVoucherRepository->get($id),
            'lines' => $this->journalVoucherRepository->lines((int) $id),
        ]);
    }

    /** What deleting this record would affect (JSON for the delete button's confirmation). */
    public function deleteCheck($id)
    {
        $this->authorize('delete', Transaction::class);

        return $this->deletionCheckResponse($this->journalVoucherRepository->deletionImpact($id));
    }

    /** Deletes the voucher with its lines (refused while vendor payments were made against it). */
    public function destroy($id)
    {
        $this->authorize('delete', Transaction::class);

        return $this->runDeletion(
            $this->journalVoucherRepository->deletionImpact($id),
            fn () => $this->journalVoucherRepository->delete($id),
            route('generalVoucher')
        );
    }
}
