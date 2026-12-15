<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A general issuance (GeneralIssuanceRepository::store / update): materials only, worker and order optional. */
class GeneralIssuanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // GeneralIssuanceController authorizes through StockPolicy
    }

    public function rules(): array
    {
        return [
            'stock_date' => ['required', 'date'],
            'issued_to' => ['nullable', 'string', 'regex:/^(employee|vendor):\d+$/'],
            'order_id' => ['nullable', 'integer', 'min:0'],
            'description' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.material_id' => ['required', 'integer', 'exists:materials,material_id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,2'],
        ];
    }

    public function messages(): array
    {
        return [
            'lines.required' => 'Add at least one material.',
            'lines.*.quantity.gt' => 'Every quantity must be greater than 0.',
        ];
    }
}
