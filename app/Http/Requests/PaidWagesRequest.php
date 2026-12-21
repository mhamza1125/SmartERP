<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Filters of the Paid Wages page (all optional). */
class PaidWagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'dfrom' => ['nullable', 'date_format:Y-m-d'],
            'dto' => ['nullable', 'date_format:Y-m-d'],
            // "employee" / "contractor" = all of them, "employee-12" = one person
            'person' => ['nullable', 'string', 'regex:/^(employee|contractor)(-\d+)?$/'],
            'slip_no' => ['nullable', 'string', 'max:30'],
        ];
    }
}
