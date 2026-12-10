<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MobileSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->tokenCan('sales:write') ?? false;
    }

    public function rules(): array
    {
        return [
            'uuid' => 'required|uuid', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'payment' => 'required|in:cash,qris,transfer', 'discount' => 'required|integer|min:0|max:1000000000',
            'paid' => 'required|integer|min:0|max:100000000000', 'party' => 'nullable|string|max:100',
            'note' => 'nullable|string|max:1000', 'total' => 'prohibited', 'stock_qty' => 'prohibited',
            'items' => 'required|array|min:1|max:100',
            'items.*' => 'array:product_id,qty,unit,price,grade_id,price_mode,price_override_reason',
            'items.*.product_id' => 'required|integer|min:1',
            'items.*.qty' => 'required|integer|min:1|max:1000000000',
            'items.*.unit' => 'required|in:kg,pcs', 'items.*.price' => 'required|integer|min:1|max:100000000',
            'items.*.grade_id' => 'nullable|integer|min:1',
            'items.*.price_mode' => 'sometimes|required|in:custom',
            'items.*.price_override_reason' => 'nullable|string|max:500|prohibited_unless:items.*.price_mode,custom',
        ];
    }
}
