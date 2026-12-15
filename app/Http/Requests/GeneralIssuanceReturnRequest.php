<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Material coming back from a general issuance (GeneralIssuanceRepository::storeReturn). */
class GeneralIssuanceReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // GeneralIssuanceController authorizes through StockPolicy
    }

    public function rules(): array
    {
        return [
            'stock_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'quantities' => ['required', 'array'],
            'quantities.*' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
        ];
    }
}
