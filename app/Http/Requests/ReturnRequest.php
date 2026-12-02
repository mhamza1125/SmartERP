<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReturnRequest extends FormRequest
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
            'receive_id' => 'required',
            'return_no' => 'required',
            'return_date' => 'required',
            'description' => '',
            // Return Items
            'receive_material_id.*' => 'required',
            'quantity.*' => 'required|numeric|min:0|decimal:0,2',
            'remarks' => '',
            // Product lines: stage the pieces are returned from (empty = the purchased stage);
            // from Rejection also the stage they were rejected at (0 = not recorded)
            'stage_id.*' => 'nullable|integer|min:0',
            'rejected_stage_id.*' => 'nullable|integer|min:0',
        ];
    }
}
