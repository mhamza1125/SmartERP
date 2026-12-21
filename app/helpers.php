<?php

use App\Helpers\NumberHelper;
use Carbon\Carbon;

if (! function_exists('formatDate')) {
    /**
     * Format a date for display as DD-MM-YYYY (e.g. 30-09-2026).
     * Null, empty, zero or unparseable dates return $default.
     * Display only - never use for form values or stored dates.
     *
     * @param  mixed  $date
     * @param  string  $default
     * @param  string  $format
     * @return string
     */
    function formatDate($date, $default = '-', $format = 'd-m-Y')
    {
        if ($date === null || $date === '' || str_starts_with((string) $date, '0000-00-00')) {
            return $default;
        }

        try {
            return Carbon::parse($date)->format($format);
        } catch (\Exception $e) {
            return $default;
        }
    }
}

if (! function_exists('formatDateTime')) {
    /**
     * Format a date-time for display as DD-MM-YYYY HH:MM.
     *
     * @param  mixed  $date
     * @param  string  $default
     * @return string
     */
    function formatDateTime($date, $default = '-')
    {
        return formatDate($date, $default, 'd-m-Y h:i A');
    }
}

if (! function_exists('numberToWords')) {
    /**
     * Convert number to words
     *
     * @param  float|int  $number
     * @return string
     */
    function numberToWords($number)
    {
        return NumberHelper::numberToWords($number);
    }
}

if (! function_exists('numberToWordsWithCurrency')) {
    /**
     * Convert number to words with currency
     *
     * @param  float|int  $number
     * @param  string  $currency
     * @return string
     */
    function numberToWordsWithCurrency($number, $currency = 'Rupees')
    {
        return NumberHelper::numberToWordsWithCurrency($number, $currency);
    }
}

if (! function_exists('generateVoucherNumber')) {
    /**
     * Generate voucher number
     *
     * @param  int  $id
     * @param  string  $prefix
     * @param  int  $padding
     * @return string
     */
    function generateVoucherNumber($id, $prefix = 'VCH', $padding = 4)
    {
        return NumberHelper::generateVoucherNumber($id, $prefix, $padding);
    }
}

if (! function_exists('generateVoucherByType')) {
    /**
     * Generate voucher number by type
     *
     * @param  int  $id
     * @param  string  $type
     * @return string
     */
    function generateVoucherByType($id, $type = 'general')
    {
        return NumberHelper::generateVoucherByType($id, $type);
    }
}

if (! function_exists('voucherNo')) {
    /**
     * Voucher number of a transaction: SLE-{year of the transaction}-{id}, e.g. SLE-2026-0042
     * (prefix TXN on the ledgers). The year is the entry's own, so a printed number never changes.
     */
    function voucherNo($transactionId, $date, string $prefix = 'SLE'): string
    {
        return $prefix.'-'.formatDate($date, date('Y'), 'Y').'-'.str_pad((string) $transactionId, 4, '0', STR_PAD_LEFT);
    }
}

if (! function_exists('wageSlipNo')) {
    /**
     * Wage slip number (WS-2612-001) of a transaction row, model or array; null when the row is not
     * a wage payment. A payment changed from Wages to another type keeps its number but shows none.
     */
    function wageSlipNo($transaction): ?string
    {
        return data_get($transaction, 'transaction_type') === 'wages' ? (data_get($transaction, 'wage_slip_no') ?: null) : null;
    }
}

if (! function_exists('printLogoUrl')) {
    /**
     * URL of the logo for printed documents, built from the request's own base URL
     * (works under a sub-folder such as http://host:8080/ERP/public).
     * Company logo when its file exists, otherwise the bundled default logo.
     */
    function printLogoUrl(?\App\Models\Company $company = null): string
    {
        $company ??= \App\Models\Company::first();

        foreach ([$company?->logo_path, $company?->logo ? 'storage/'.$company->logo : null] as $path) {
            $path = ltrim((string) $path, '/');
            if ($path !== '' && is_file(public_path($path))) {
                return asset($path);
            }
        }

        return asset('assets/print-logo.png');
    }
}

if (! function_exists('transactionLabel')) {
    /**
     * Display name of a transactions.transaction_type or transaction_to value
     * ("generalVoucher" -> "Journal Voucher", "advance" -> "Loan Given", "vendor" -> "Vendor").
     */
    function transactionLabel(?string $value): string
    {
        $labels = \App\Repositories\TransactionRepository::TYPE_LABELS + ['admin' => 'Opening Balance'];

        return $labels[$value] ?? ucfirst((string) $value);
    }
}

if (! function_exists('customerLabel')) {
    /**
     * A customer as shown on the cash / bank / transaction pages: "CU0014 - Name" for users allowed
     * to see customer names (Gate customer-names, Admin), otherwise just "CU0014".
     * customerLabel($no, $fname, $lname)
     */
    function customerLabel($customerNo, ...$nameParts): string
    {
        $no = trim((string) $customerNo);
        $name = trim(implode(' ', array_map(fn ($part) => trim((string) $part), $nameParts)));
        if ($name === '' || ! auth()->user()?->can('customer-names')) {
            return $no;
        }

        return $no === '' ? $name : $no.' - '.$name;
    }
}

if (! function_exists('financialDateAttributes')) {
    /**
     * min / max attributes of a financial date field: yesterday to today (App\Support\FinancialDate).
     * Native date boxes use min / max; the date picker (.datepicker, custom.js) reads data-min-date /
     * data-max-date. $keep = the entry's stored date on an edit (stays selectable).
     * Output: min="2026-12-06" max="2026-12-07" data-min-date="..." data-max-date="..."
     */
    function financialDateAttributes($keep = null): \Illuminate\Support\HtmlString
    {
        $range = \App\Support\FinancialDate::inputRange($keep);

        return new \Illuminate\Support\HtmlString(sprintf(
            'min="%1$s" max="%2$s" data-min-date="%1$s" data-max-date="%2$s" data-window-min="%3$s"',
            e($range['min']), e($range['max']), e(\App\Support\FinancialDate::earliest())
        ));
    }
}

if (! function_exists('financialDateHint')) {
    /** The line under a financial date field: "Yesterday or today only (06-12-2026 to 07-12-2026)". */
    function financialDateHint(): \Illuminate\Support\HtmlString
    {
        return new \Illuminate\Support\HtmlString('<small class="form-text text-muted">Yesterday or today only ('
            .e(formatDate(\App\Support\FinancialDate::earliest())).' to '.e(formatDate(\App\Support\FinancialDate::today())).')</small>');
    }
}
