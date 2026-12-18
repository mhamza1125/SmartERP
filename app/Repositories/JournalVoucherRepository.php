<?php

namespace App\Repositories;

use App\Exceptions\DocumentLockedException;
use App\Models\JournalVoucher;
use App\Models\Transaction;
use App\Support\DeletionImpact;
use App\Support\DocumentNumbers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Journal vouchers: a header plus two or more lines, total debit = total credit. They never touch
 * cash or a bank: every line is a transactions row of type generalVoucher, which all cash / bank
 * queries leave out.
 *
 * transactions.debit / credit are written from the cash side everywhere in the app, so a line's
 * standard side is turned round when it is stored (columns()); jv_debit / jv_credit keep the side
 * as entered, in PKR, for the voucher itself.
 */
class JournalVoucherRepository implements GlobalInterface
{
    /** transaction_to of a line: the accounts a journal voucher may post to (never cash / bank). */
    public const PARTIES = ['vendor', 'contractor', 'employee', 'customer', 'expense'];

    public function all()
    {
        return JournalVoucher::orderByDesc('journal_voucher_id')->get();
    }

    public function get($id)
    {
        return JournalVoucher::findOrFail($id);
    }

    public static function accountExists(string $party, int $id): bool
    {
        return match ($party) {
            'vendor' => DB::table('vendors')->where('vendor_id', $id)->where('vendor_type', '0')->exists(),
            'contractor' => DB::table('vendors')->where('vendor_id', $id)->where('vendor_type', '1')->exists(),
            'employee' => DB::table('employees')->where('employee_id', $id)->exists(),
            'customer' => DB::table('customers')->where('customer_id', $id)->exists(),
            'expense' => DB::table('heads')->where('head_id', $id)->where('head_type_id', 7)->exists(),
            default => false,
        };
    }

    /** Accounts of the line's select box: [group label => ["vendor:12" => [label, currency (customers only)]]]. */
    public function accounts(): array
    {
        $vendors = fn (string $type, string $party) => DB::table('vendors')->where('vendor_type', $type)->orderBy('vendor_no')
            ->get(['vendor_id', 'vendor_no', 'fname'])
            ->mapWithKeys(fn ($v) => ["{$party}:{$v->vendor_id}" => ['label' => $v->vendor_no.' - '.$v->fname, 'currency' => null]])->all();

        return [
            'Expense Heads' => DB::table('heads')->where('head_type_id', 7)->orderBy('name')->get(['head_id', 'name'])
                ->mapWithKeys(fn ($h) => ["expense:{$h->head_id}" => ['label' => $h->name, 'currency' => null]])->all(),
            'Vendors' => $vendors('0', 'vendor'),
            'Contractors' => $vendors('1', 'contractor'),
            'Employees' => DB::table('employees')->orderBy('employee_no')->get(['employee_id', 'employee_no', 'name'])
                ->mapWithKeys(fn ($e) => ["employee:{$e->employee_id}" => ['label' => $e->employee_no.' - '.$e->name, 'currency' => null]])->all(),
            'Customers' => DB::table('customers')->leftJoin('heads', 'heads.head_id', '=', 'customers.currency_id')->orderBy('customer_no')
                ->get(['customer_id', 'customer_no', 'fname', 'lname', 'heads.name as currency'])
                ->mapWithKeys(fn ($c) => ["customer:{$c->customer_id}" => ['label' => customerLabel($c->customer_no, $c->fname, $c->lname), 'currency' => $c->currency ?: 'Currency']])->all(),
        ];
    }

    /**
     * Lines of one or more vouchers in entry order, ready to show: account (party name), jv_debit,
     * jv_credit, cc_amount + currency (customer lines), note (the line's own description) and paid
     * (vendor payments made against the line).
     */
    public function lines(int|array $ids): Collection
    {
        $lines = DB::table('transactions')
            ->whereIn('transactions.journal_voucher_id', (array) $ids)
            ->leftJoin('customers', fn ($join) => $join->on('customers.customer_id', '=', 'transactions.payee_id')->where('transactions.transaction_to', 'customer'))
            ->leftJoin('heads as currency', 'currency.head_id', '=', 'customers.currency_id')
            ->select('transactions.*', 'currency.name as currency')
            ->selectSub(fn ($q) => $q->from('transactions as pay')->whereColumn('pay.voucher_id', 'transactions.transaction_id')
                ->where('pay.transaction_type', 'payment')->selectRaw('COALESCE(SUM(pay.credit), 0)'), 'paid')
            ->orderBy('transactions.transaction_id')
            ->get();
        $info = app(TransactionRepository::class)->describe($lines->pluck('transaction_id'));

        return $lines->each(function ($line) use ($info) {
            $line->account = $info[$line->transaction_id]->party ?? '-';
            $line->note = trim((string) $line->description);
        });
    }

    public function store(array $data)
    {
        return DocumentNumbers::saving(function () use ($data) {
            $voucher = JournalVoucher::create($this->header($data) + [
                'jv_no' => (new DocumentNumbers())->nextJournalVoucherNo(),
                'created_by' => auth()->id(),
            ]);
            foreach ($data['lines'] as $line) {
                Transaction::create($this->row($voucher, $line) + ['created_by' => auth()->id()]);
            }

            return $voucher->journal_voucher_id;
        });
    }

    /**
     * Lines are changed in place: vendor payments point at the line they settle (voucher_id), so a
     * line with payments keeps its account and stays a credit of at least what was paid.
     */
    public function update($id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $voucher = JournalVoucher::whereKey($id)->lockForUpdate()->firstOrFail();
            $existing = Transaction::where('journal_voucher_id', $id)->lockForUpdate()->get()->keyBy('transaction_id');
            $paid = Transaction::whereIn('voucher_id', $existing->keys())->where('transaction_type', 'payment')
                ->groupBy('voucher_id')->selectRaw('voucher_id, SUM(credit) as paid')->pluck('paid', 'voucher_id');

            $voucher->update($this->header($data));
            $kept = [];
            foreach ($data['lines'] as $line) {
                $row = $this->row($voucher, $line);
                $current = $existing->get((int) ($line['transaction_id'] ?? 0));
                if (! $current || in_array($current->transaction_id, $kept, true)) {
                    Transaction::create($row + ['created_by' => auth()->id()]);

                    continue;
                }
                $kept[] = $current->transaction_id;
                if ($paid->has($current->transaction_id)) {
                    $amount = (float) $paid[$current->transaction_id];
                    if ($row['transaction_to'] !== $current->transaction_to || $row['payee_id'] !== (int) $current->payee_id
                        || (float) $row['jv_credit'] + 0.005 < $amount) {
                        $this->refusePaid($current, $amount);
                    }
                }
                $current->update($row);
            }
            foreach ($existing as $transactionId => $line) {
                if (! in_array($transactionId, $kept, true)) {
                    if ($paid->has($transactionId)) {
                        $this->refusePaid($line, (float) $paid[$transactionId]);
                    }
                    $line->delete();
                }
            }

            return $voucher->journal_voucher_id;
        });
    }

    private function refusePaid(Transaction $line, float $paid): never
    {
        $vendor = DB::table('vendors')->where('vendor_id', $line->getOriginal('payee_id'))->value('vendor_no');

        throw new DocumentLockedException('Vendor '.$vendor.' has already been paid '.number_format($paid, 2)
            .' against this voucher: that line must keep its account and a credit of at least that amount. Delete the payment first.');
    }

    private function header(array $data): array
    {
        return [
            'voucher_date' => $data['voucher_date'],
            'description' => $data['description'],
            'total' => round(array_sum(array_map(fn ($line) => (float) ($line['debit'] ?? 0), $data['lines'])), 2),
        ];
    }

    /** One line as a transactions row. */
    private function row(JournalVoucher $voucher, array $line): array
    {
        [$party, $accountId] = explode(':', $line['account']);
        $debit = round((float) ($line['debit'] ?? 0), 2);
        $credit = round((float) ($line['credit'] ?? 0), 2);

        return $this->columns($party, $debit, $credit, round((float) ($line['cc_amount'] ?? 0), 2)) + [
            'journal_voucher_id' => $voucher->journal_voucher_id,
            'transaction_to' => $party,
            'transaction_type' => 'generalVoucher',
            'transaction_date' => $voucher->voucher_date,
            'payee_id' => (int) $accountId,
            'payee_bank_id' => 0,
            'bank_id' => 0,
            'jv_debit' => $debit ?: null,
            'jv_credit' => $credit ?: null,
            'description' => trim((string) ($line['description'] ?? '')) ?: $voucher->description,
        ];
    }

    /**
     * The line as the ledgers read it.
     *  - vendor / contractor / employee: a credit (we owe them more) is stored in debit, a debit in credit
     *  - expense: a debit (expense incurred) is stored in credit, a credit (reversal) in debit
     *  - customer: the ledger is in their currency, so the amount is cc_amount; a debit (charged to
     *    them) has debit NULL / credit 0, a credit has debit 0 / credit NULL
     */
    private function columns(string $party, float $debit, float $credit, float $ccAmount): array
    {
        if ($party === 'customer') {
            return [
                'cc_amount' => $ccAmount,
                'debit' => $debit > 0 ? null : 0,
                'credit' => $debit > 0 ? 0 : null,
                'ledger_flag' => 0,
            ];
        }

        return [
            'cc_amount' => null,
            'debit' => $credit > 0 ? $credit : null,
            'credit' => $debit > 0 ? $debit : null,
            'ledger_flag' => $party === 'expense' ? 0 : 1,
        ];
    }

    public function deletionImpact($id): DeletionImpact
    {
        $voucher = JournalVoucher::findOrFail($id);
        $impact = DeletionImpact::for('Journal voucher '.$voucher->jv_no);
        $lineIds = Transaction::where('journal_voucher_id', $id)->pluck('transaction_id');
        $payments = Transaction::whereIn('voucher_id', $lineIds)->where('transaction_type', 'payment')->pluck('transaction_id');
        if ($payments->isNotEmpty()) {
            $impact->block($payments->count().' vendor payment(s) were made against this voucher (#'.$payments->implode(', #').'); delete those payments first');
        }
        $impact->cascadeIf($lineIds->count(), 'voucher line');
        $impact->note('Party ledgers and expenses are recalculated without it. Cash and bank balances do not change.');

        return $impact;
    }

    public function delete($id)
    {
        $voucher = JournalVoucher::findOrFail($id);
        Transaction::where('journal_voucher_id', $id)->get()->each->delete();

        return $voucher->delete();
    }
}
