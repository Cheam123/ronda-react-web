<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderLine extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'quantity',
        'unit_price',
        'line_total',
        'suggested',
        'product_suggestion_id',
    ];

    protected $casts = [
        'quantity'   => 'float',
        'unit_price' => 'float',
        'line_total' => 'float',
        'suggested'  => 'boolean',
    ];

    /** The product suggestion this line was started from, when it was. */
    public function suggestion()
    {
        return $this->belongsTo(ProductSuggestion::class, 'product_suggestion_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }
}
