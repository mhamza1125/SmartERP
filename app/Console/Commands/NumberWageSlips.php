<?php

namespace App\Console\Commands;

use App\Repositories\TransactionRepository;
use Illuminate\Console\Command;

/**
 * One-off after migration 2026_12_21_000001: gives the wage payments saved before it their slip
 * number, oldest first, in the series of the month each was paid. Only fills empty numbers;
 * amounts, dates and existing numbers never change. Safe to run again.
 */
class NumberWageSlips extends Command
{
    protected $signature = 'wages:number-slips {--dry-run : list the payments without a number, change nothing}';

    protected $description = 'Give older wage payments their wage slip number (WS-YYMM-NNN)';

    public function handle(TransactionRepository $transactions): int
    {
        if ($this->option('dry-run')) {
            $this->info($transactions->unnumberedWages()->count().' wage payments have no slip number. Nothing was changed.');

            return self::SUCCESS;
        }

        $numbered = $transactions->numberOldWageSlips();
        $this->table(['Transaction', 'Wage Slip No'], $numbered->map(fn ($no, $id) => [$id, $no])->values()->all());
        $this->info($numbered->count().' wage payments numbered.');

        return self::SUCCESS;
    }
}
