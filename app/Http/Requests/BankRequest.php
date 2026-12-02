<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BankRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'bank_holder' => 'required|max:255',
            'banker_id' => 'required|max:255',
            'account_title' => 'required|max:255',
            'account' => 'required|max:255',
            'iban' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'branch_code' => 'nullable|string|max:255',
            'swift_code' => 'nullable|string|max:255',
            'head_id' => 'required',
            'credit' => 'nullable|numeric|decimal:0,2',
        ];
    }
}
