<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProductMaterialRequest extends FormRequest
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
            'product_type_id' => 'required',
            // 'box_id' => 'required',
            // 'bqty' => 'required',
            // Purchase Items
            'material_id.*' => 'required',
            'quantity.*' => 'required|numeric|min:0', // per piece ratio: more than 2 decimals
        ];
    }
}
