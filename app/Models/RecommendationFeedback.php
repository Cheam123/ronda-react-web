<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a rep did with one product suggestion at an outlet. Rows are only ever
 * added: the newest per outlet and product is its answer, and the rest is the
 * history. Answers given before product suggestions were about drink ideas
 * and keep their drink (recipe_id) instead of a product.
 */
class RecommendationFeedback extends Model
{
    protected $table = 'recommendation_feedback';

    /** What happened when the rep had the suggestion. */
    public const STATUSES = [
        'interested'     => 'Interested',
        'not_interested' => 'Not interested',
        'already_using'  => 'Already using a similar product',
        'not_pitched'    => 'Not pitched',
    ];

    /** What a rep can send: an answer, or "cleared" to take the last one back. */
    public const CHOICES = ['interested', 'not_interested', 'already_using', 'not_pitched', 'cleared'];

    /** Answers that mean the rep put the product to the customer. "Not pitched" never counts as turned down. */
    public const PITCHED = ['interested', 'not_interested', 'already_using'];

    /** Answers that keep a product off the outlet's list for a while (ife.recommendation.products.hide_days). */
    public const HIDES = ['not_interested', 'already_using'];

    /** Why the customer wasn't interested. Optional. */
    public const REASONS = [
        'too_expensive' => 'Too expensive',
        'not_relevant'  => 'Not relevant to the menu',
        'no_demand'     => 'Not enough demand',
        'has_supplier'  => 'Already has a supplier',
        'other'         => 'Other',
    ];

    protected $fillable = [
        'lead_id', 'recipe_id', 'product_id', 'product_suggestion_id', 'menu_scan_id', 'user_id', 'status', 'reason', 'note',
    ];

    /**
     * The newest answer per product at this outlet, with the reason and note.
     * An answer that was taken back is left out.
     *
     * @return array{product_feedback: array<int, string>, product_reasons: array<int, string>, product_notes: array<int, string>}
     */
    public static function answersFor(Leads $lead): array
    {
        $feedback = [];
        $reasons  = [];
        $notes    = [];

        foreach (self::latestProductsByLead([$lead->id])[$lead->id] ?? [] as $productId => $row) {
            if ($row->status === 'cleared') {
                continue;
            }
            $feedback[$productId] = $row->status;
            if ($row->reason !== null) {
                $reasons[$productId] = $row->reason;
            }
            if ($row->note !== null && $row->note !== '') {
                $notes[$productId] = $row->note;
            }
        }

        return ['product_feedback' => $feedback, 'product_reasons' => $reasons, 'product_notes' => $notes];
    }

    public function lead()
    {
        return $this->belongsTo(Leads::class, 'lead_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }

    public function suggestion()
    {
        return $this->belongsTo(ProductSuggestion::class, 'product_suggestion_id');
    }

    public function recipe()
    {
        return $this->belongsTo(Recipe::class, 'recipe_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * Newest answer per product for the given outlets.
     *
     * @param int[]|null $leadIds null for every outlet
     * @return array<int, array<int, self>> lead id => product id => newest row
     */
    public static function latestProductsByLead(?array $leadIds = null): array
    {
        $rows = self::query()
            ->whereNotNull('product_id')
            ->when($leadIds !== null, fn ($query) => $query->whereIn('lead_id', $leadIds))
            ->orderBy('id')
            ->get(['id', 'lead_id', 'product_id', 'product_suggestion_id', 'status', 'reason', 'note', 'created_at']);

        $latest = [];
        foreach ($rows as $row) {
            $latest[$row->lead_id][$row->product_id] = $row;
        }

        return $latest;
    }

    /**
     * Newest answer per drink, from before product suggestions (Admin >
     * Drinks still shows what reps said about each drink idea).
     *
     * @param int[]|null $leadIds null for every outlet
     * @return array<int, array<int, self>> lead id => recipe id => newest row
     */
    public static function latestDrinksByLead(?array $leadIds = null): array
    {
        $rows = self::query()
            ->whereNotNull('recipe_id')
            ->when($leadIds !== null, fn ($query) => $query->whereIn('lead_id', $leadIds))
            ->orderBy('id')
            ->get(['id', 'lead_id', 'recipe_id', 'status', 'reason', 'created_at']);

        $latest = [];
        foreach ($rows as $row) {
            $latest[$row->lead_id][$row->recipe_id] = $row;
        }

        return $latest;
    }

    /** Why a drink idea was declined, before product suggestions. Admin > Drinks shows these. */
    public const DRINK_REASONS = [
        'too_expensive'       => 'Too expensive',
        'has_supplier'        => 'Already has a supplier',
        'not_on_menu'         => 'Not on their menu',
        'not_their_customers' => 'Not their customers',
        'other'               => 'Other',
    ];
}
