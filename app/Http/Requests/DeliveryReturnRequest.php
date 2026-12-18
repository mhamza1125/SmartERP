<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class DeliveryReturnRequest extends FormRequest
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
            'return_no' => 'required|string|max:255',
            'delivery_id' => 'required|integer|exists:deliveries,delivery_id',
            'return_date' => 'required|date',
            'return_reason' => 'required|string|max:255',
            'description' => 'nullable|string',
            'stock_item_id.*' => 'required|integer|exists:stock_items,stock_item_id',
            'return_quantity.*' => 'required|numeric|min:0|decimal:0,2',
            'reason.*' => 'nullable|string|max:255',
        ];
    }

    /**
     * The lines must be the delivery's own, and no line can be returned beyond what was delivered
     * (less its other returns): the customer is credited for exactly what is returned.
     * On an edit the delivery is the return's own, whatever the form says.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $returnId = (int) $this->route('id');
            $deliveryId = $returnId
                ? DB::table('delivery_returns')->where('delivery_return_id', $returnId)->value('delivery_id')
                : $this->input('delivery_id');
            $delivered = DB::table('stock_items')
                ->join('deliveries', 'deliveries.stock_id', '=', 'stock_items.stock_id')
                ->where('deliveries.delivery_id', $deliveryId)
                ->pluck('stock_items.quantity', 'stock_items.stock_item_id');
            $returned = DB::table('delivery_return_items')
                ->whereIn('stock_item_id', $delivered->keys())
                ->where('delivery_return_id', '!=', $returnId)
                ->groupBy('stock_item_id')
                ->selectRaw('stock_item_id, SUM(quantity) as quantity')
                ->pluck('quantity', 'stock_item_id');

            $asked = [];
            foreach ((array) $this->input('return_quantity') as $key => $quantity) {
                $line = (int) ($this->input('stock_item_id')[$key] ?? 0);
                $asked[$line] = ($asked[$line] ?? 0) + (float) $quantity;
            }
            foreach (array_filter($asked) as $line => $quantity) {
                if (! $delivered->has($line)) {
                    $validator->errors()->add('stock_item_id', 'A returned line does not belong to this delivery.');
                    continue;
                }
                $left = (float) $delivered[$line] - (float) ($returned[$line] ?? 0);
                if ($quantity - $left > 0.001) {
                    $validator->errors()->add('return_quantity', 'Return quantity '.number_format($quantity, 2)
                        .' is more than the '.number_format(max(0, $left), 2).' still with the customer.');
                }
            }
        });
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'return_no.required' => 'Return number is required.',
            'delivery_id.required' => 'Delivery ID is required.',
            'delivery_id.exists' => 'Selected delivery does not exist.',
            'return_date.required' => 'Return date is required.',
            'return_reason.required' => 'Return reason is required.',
            'stock_item_id.*.required' => 'Stock item is required.',
            'stock_item_id.*.exists' => 'Selected stock item does not exist.',
            'return_quantity.*.required' => 'Return quantity is required.',
            'return_quantity.*.min' => 'Return quantity must be greater than or equal to 0.',
        ];
    }
}
