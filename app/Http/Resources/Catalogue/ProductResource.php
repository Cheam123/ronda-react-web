<?php

namespace App\Http\Resources\Catalogue;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A catalogue product.
 *
 * @mixin \App\Models\Product
 */
class ProductResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'                => $this->id,
            'sku'               => $this->sku,
            'name'              => $this->name,
            'category'          => $this->category,
            'unit'              => $this->unit,
            'unit_price'        => $this->unit_price,
            'is_halal'          => $this->is_halal,
            'base_monthly_qty'  => $this->base_monthly_qty,
            'description'       => $this->description,
            'is_active'         => (bool) $this->is_active,
            // What product suggestions match it on. Empty means "from its drinks", or any.
            'outlet_types'      => array_map('intval', $this->outlet_types ?? []),
            'customer_groups'   => array_values($this->customer_groups ?? []),
            'price_tier'        => $this->price_tier,
            'applications'      => array_values($this->applications ?? []),
            'menu_tags'         => array_values($this->menu_tags ?? []),
            'complements'       => array_map('intval', $this->complements ?? []),
            'order_lines_count' => $this->whenCounted('orderLines'),
            // Active drinks that use it, so retiring it can say which stop being suggested.
            'drinks'            => $this->whenLoaded('drinks', fn () => $this->drinks->pluck('name')->values()->all()),
            // Every drink that uses it, retired ones too: any keeps it from being deleted.
            'recipes_count'     => $this->whenCounted('recipes'),
        ];
    }
}
