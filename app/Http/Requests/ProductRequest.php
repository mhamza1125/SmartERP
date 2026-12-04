<?php

namespace App\Http\Requests;

use App\Support\Uploads;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class ProductRequest extends FormRequest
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
            'category_id' => 'required',
            'article_no' => 'required|max:255',
            'hs_code' => 'nullable|max:255',
             'name' => 'required|max:255',
            'unit_id' => 'required',
            'product_status' => 'required',
            'size_id' => 'required|array|min:1',
            'size_id.*' => 'integer|exists:heads,head_id',
            'stage_ids' => 'nullable|array',
            'stage_ids.*' => 'integer|exists:heads,head_id',
            'opening_stock_size_id' => 'nullable|array',
            'opening_stock_stage_id' => 'nullable|array',
            'opening_stock_quantity' => 'nullable|array',
            'opening_stock_size_id.*' => 'nullable|exists:heads,head_id',
            'opening_stock_stage_id.*' => 'nullable|exists:heads,head_id',
            'opening_stock_quantity.*' => 'nullable|numeric|min:0|decimal:0,2',
            'component_quantity.*' => 'nullable|numeric|min:0|decimal:0,2',
            'description' => '',
            // Checked before anything is saved (the controller stores files after the product).
            'image' => 'nullable|array',
            'image.*' => Uploads::imageRules(),
            'file' => 'nullable|array',
            'file.*' => Uploads::productFileRules(),
            'file_title' => 'nullable|array',
            'file_title.*' => 'nullable|string|max:255',
        ];
    }

    /**
     * Opening stock rows must each name a ticked size and stage, and a size + stage may be listed
     * only once: each row is saved as one stock line, so two rows for the same size and stage
     * would add up, which is never what was meant.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $sizes = array_map('intval', (array) $this->input('size_id', []));
            $stages = array_map('intval', (array) $this->input('stage_ids', []));
            $stageIds = (array) $this->input('opening_stock_stage_id', []);
            $quantities = (array) $this->input('opening_stock_quantity', []);
            $seen = [];
            foreach ((array) $this->input('opening_stock_size_id', []) as $i => $sizeId) {
                $stageId = $stageIds[$i] ?? null;
                if (! $sizeId && ! $stageId && ($quantities[$i] ?? '') === '') {
                    continue;   // an empty row
                }
                $row = 'Opening stock row '.($i + 1);
                if (! $sizeId || ! $stageId) {
                    $validator->errors()->add("opening_stock_size_id.$i", "$row: choose a size and a stage.");
                } elseif (! in_array((int) $sizeId, $sizes, true)) {
                    $validator->errors()->add("opening_stock_size_id.$i", "$row: size {$this->headName($sizeId)} is not ticked under Sizes. Tick it or remove the row.");
                } elseif (! in_array((int) $stageId, $stages, true)) {
                    $validator->errors()->add("opening_stock_stage_id.$i", "$row: stage {$this->headName($stageId)} is not ticked under Stages. Tick it or remove the row.");
                } elseif (isset($seen["$sizeId|$stageId"])) {
                    $validator->errors()->add("opening_stock_stage_id.$i", "$row: {$this->headName($sizeId)} / {$this->headName($stageId)} is already on row {$seen["$sizeId|$stageId"]}. Enter its quantity on one row only.");
                } else {
                    $seen["$sizeId|$stageId"] = $i + 1;
                }
            }
        });
    }

    /**
     * The form's opening stock: "size_id|stage_id" => quantity, rows above 0 only.
     * Use after validation (each size + stage is then listed once).
     *
     * @return array<string, float>
     */
    public function openingStock(): array
    {
        $stageIds = (array) $this->input('opening_stock_stage_id', []);
        $quantities = (array) $this->input('opening_stock_quantity', []);
        $rows = [];
        foreach ((array) $this->input('opening_stock_size_id', []) as $i => $sizeId) {
            $quantity = round((float) ($quantities[$i] ?? 0), 2);
            if ($sizeId && ! empty($stageIds[$i]) && $quantity > 0) {
                $rows[(int) $sizeId.'|'.(int) $stageIds[$i]] = $quantity;
            }
        }

        return $rows;
    }

    private function headName($headId): string
    {
        return (string) (DB::table('heads')->where('head_id', $headId)->value('name') ?? '#'.$headId);
    }
}
