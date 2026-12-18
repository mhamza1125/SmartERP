<?php

namespace App\Http\Requests;

use App\Repositories\JournalVoucherRepository;
use App\Support\FinancialDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Journal voucher (new and edit): two or more lines, each with one account and either a debit or
 * a credit in PKR, total debit = total credit. A customer line also needs the amount in the
 * customer's currency, which is what their ledger is kept in. Cash and banks are not accounts here.
 */
class JournalVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Transaction policy, in the controller
    }

    public function rules(): array
    {
        $id = (int) $this->route('id');
        $keep = $id ? DB::table('journal_vouchers')->where('journal_voucher_id', $id)->value('voucher_date') : null;

        return [
            'voucher_date' => ['bail', 'required', 'date', FinancialDate::rule($keep)],
            'description' => 'required|string|max:2000',
            'lines' => 'required|array|min:2|max:100',
            'lines.*.transaction_id' => 'nullable|integer',
            'lines.*.account' => ['required', 'string', 'regex:/^('.implode('|', JournalVoucherRepository::PARTIES).'):[1-9]\d*$/'],
            'lines.*.description' => 'nullable|string|max:1000',
            'lines.*.debit' => 'nullable|numeric|min:0|max:9999999999999|decimal:0,2',
            'lines.*.credit' => 'nullable|numeric|min:0|max:9999999999999|decimal:0,2',
            'lines.*.cc_amount' => 'nullable|numeric|min:0|max:9999999999999|decimal:0,2',
        ];
    }

    public function messages(): array
    {
        return [
            'lines.required' => 'Add at least two lines.',
            'lines.min' => 'A journal voucher needs at least two lines.',
            'lines.*.account.required' => 'Select the account of every line.',
            'lines.*.account.regex' => 'Select a valid account for every line.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $debit = $credit = 0.0;
            $number = 0;
            foreach ($this->input('lines') as $key => $line) {
                $number++;
                $lineDebit = (float) ($line['debit'] ?? 0);
                $lineCredit = (float) ($line['credit'] ?? 0);
                $debit += $lineDebit;
                $credit += $lineCredit;
                [$party, $accountId] = explode(':', $line['account']);

                if (($lineDebit > 0) === ($lineCredit > 0)) {
                    $validator->errors()->add("lines.{$key}.debit", "Line {$number}: enter either a debit or a credit amount.");
                }
                if (! JournalVoucherRepository::accountExists($party, (int) $accountId)) {
                    $validator->errors()->add("lines.{$key}.account", "Line {$number}: the selected account does not exist.");
                }
                if ($party === 'customer' && (float) ($line['cc_amount'] ?? 0) <= 0) {
                    $validator->errors()->add("lines.{$key}.cc_amount", "Line {$number}: enter the amount in the customer's currency.");
                }
            }
            if (round($debit - $credit, 2) != 0) {
                $validator->errors()->add('lines', 'Total debit ('.number_format($debit, 2).') must equal total credit ('.number_format($credit, 2).').');
            }
        });
    }
}
