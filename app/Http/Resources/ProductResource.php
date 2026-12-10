<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => (int) $this->id, 'sku' => $this->sku, 'name' => $this->name,
            'category' => $this->category, 'unit' => $this->unit, 'price' => (int) $this->price,
            'stock_qty' => (int) $this->stock_qty, 'minimum_qty' => (int) $this->minimum_qty,
            'active' => (bool) $this->active, 'updated_at' => $this->updated_at,
            'minimum_sale_price' => isset($this->minimum_sale_price) ? (int) $this->minimum_sale_price : null,
            'grades' => $this->grades ?? []];
    }
}
