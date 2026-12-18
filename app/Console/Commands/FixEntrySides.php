<?php

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Repositories\TransactionRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Entries the application saved on the wrong side until 2026-12-18:
 *  - bank:     opening balance of a bank account, saved as money out (credit) instead of in (debit)
 *  - delivery: expenses entered on a delivery, saved as money in (debit) instead of out (credit)
 *
 * Without --apply it only lists them with every cash / bank balance before and after. Review that
 * list first: an account already corrected by hand (Balance Adjustment) would be corrected twice,
 * and an overdrawn bank account may have been meant as a credit. Leave those out with --except.
 * Amounts, dates and accounts never change, only the side. Safe to run again.
 */
class FixEntrySides extends Command
{
    protected $signature = 'finance:fix-entry-sides
        {--only= : bank or delivery (default: both)}
        {--except= : transaction ids to leave as they are, comma separated}
        {--apply : save the corrections (default: list only)}';

    protected $description = 'List (or correct with --apply) bank opening balances and delivery expenses saved on the wrong side';

    public function handle(TransactionRepository $transactions): int
    {
        $only = $this->option('only');
        if ($only !== null && ! in_array($only, ['bank', 'delivery'], true)) {
            $this->error('--only must be bank or delivery.');

            return self::INVALID;
        }
        $except = array_filter(array_map('intval', explode(',', (string) $this->option('except'))));

        return DB::transaction(function () use ($transactions, $only, $except) {
            $rows = $this->wrongRows($only, $except);
            if ($rows->isEmpty()) {
                $this->info('Nothing to correct.');

                return self::SUCCESS;
            }

            $names = DB::table('banks')->pluck('account_title', 'bank_id');
            $name = fn ($bankId) => (int) $bankId === 0 ? 'Cash' : ($names[$bankId] ?? 'Bank').' (#'.$bankId.')';
            $details = $transactions->describe($rows->pluck('transaction_id'));
            $this->table(['ID', 'Date', 'Entry', 'Account', 'Now', 'Corrected'], $rows->map(function ($row) use ($name, $details) {
                $isBank = $row->transaction_type === 'openingBalance';
                $amount = number_format((float) ($isBank ? $row->credit : $row->debit), 2);

                return [$row->transaction_id, $row->transaction_date, $details[$row->transaction_id]->narration ?? '', $name($row->bank_id),
                    ($isBank ? 'out ' : 'in ').$amount, ($isBank ? 'in ' : 'out ').$amount];
            })->all());

            // What moving the rows to the other side does to each account
            $this->table(['Account', 'Entries', 'Balance now', 'Balance after'], $rows->groupBy('bank_id')->map(function ($group, $bankId) use ($transactions, $name) {
                $balance = $transactions->accountBalance((int) $bankId);
                $change = $group->filter(fn ($row) => (int) $row->ledger_flag !== 0)->sum(fn ($row) => 2 * ((float) $row->credit - (float) $row->debit));

                return [$name($bankId), $group->count(), number_format($balance, 2), number_format($balance + $change, 2)];
            })->values()->all());

            if (! $this->option('apply')) {
                $this->warn($rows->count().' entries listed. Nothing was changed; run again with --apply to correct them (back up the database first).');

                return self::SUCCESS;
            }
            foreach ($rows as $row) {
                $row->update(['debit' => $row->credit, 'credit' => $row->debit]);
            }
            $this->info($rows->count().' entries corrected.');

            return self::SUCCESS;
        });
    }

    private function wrongRows(?string $only, array $except)
    {
        $empty = fn (string $column) => fn ($q) => $q->whereNull($column)->orWhere($column, 0);

        return Transaction::where(function ($q) use ($only, $empty) {
            if ($only !== 'delivery') {
                $q->orWhere(fn ($q) => $q->where('transaction_to', 'admin')->where('transaction_type', 'openingBalance')
                    ->where('bank_id', '>', 0)->where('credit', '>', 0)->where($empty('debit')));
            }
            if ($only !== 'bank') {
                $q->orWhere(fn ($q) => $q->where('transaction_to', 'expense')->where('transaction_type', 'deliveryExpense')
                    ->where('debit', '>', 0)->where($empty('credit')));
            }
        })
            ->whereNotIn('transaction_id', $except)
            ->orderBy('bank_id')->orderBy('transaction_id')
            ->when($this->option('apply'), fn ($q) => $q->lockForUpdate())
            ->get();
    }
}
