<?php

namespace App\Http\Requests;

/** Edit Bill of Materials: the add form's rules; the product size comes from the URL. */
class ProductMaterialUpdateRequest extends ProductMaterialRequest
{
    public function rules(): array
    {
        return array_diff_key(parent::rules(), ['product_type_id' => true])
            + ['material_id' => 'required|array', 'quantity' => 'required|array'];
    }
}
