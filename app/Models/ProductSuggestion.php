<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A product Ronda showed a rep for an outlet, as it was then: its fit, each
 * part of it, the reasons, what it was based on and the settings version.
 * Its scores are never changed afterwards; when the fit or the version
 * changes, the next showing is a new row. Only last_shown_at moves.
 */
class ProductSuggestion extends Model
{
    protected $fillable = [
        'lead_id',
        'product_id',
        'suggestion_version_id',
        'score',
        'rank',
        'parts',
        'reasons',
        'inputs',
        'quantity',
        'monthly_value',
        'first_shown_at',
        'last_shown_at',
    ];

    protected $casts = [
        'score'          => 'float',
        'rank'           => 'integer',
        'parts'          => 'array',
        'reasons'        => 'array',
        'inputs'         => 'array',
        'quantity'       => 'float',
        'monthly_value'  => 'float',
        'first_shown_at' => 'datetime',
        'last_shown_at'  => 'datetime',
    ];

    public function lead()
    {
        return $this->belongsTo(Leads::class, 'lead_id')->withTrashed();
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }

    public function version()
    {
        return $this->belongsTo(SuggestionVersion::class, 'suggestion_version_id');
    }

    public function answers()
    {
        return $this->hasMany(RecommendationFeedback::class, 'product_suggestion_id');
    }

    public function orderLines()
    {
        return $this->hasMany(OrderLine::class, 'product_suggestion_id');
    }
}
