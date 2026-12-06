<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Models\Leads;
use App\Models\RecommendationFeedback;
use App\Services\Recommendation\ProductSuggestions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * What a rep did with a product suggestion: JSON endpoint the outlet page
 * calls with axios. Anyone who can open the outlet can answer (a rep: their
 * own outlets).
 */
class RecommendationFeedbackController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function store(Request $request, ProductSuggestions $suggestions, $id)
    {
        $user = Auth::guard('web')->user();
        abort_unless($user->can('view_lead'), 403);

        $lead = Leads::visibleTo($user)->findOrFail($id);

        $suggestions->answer($lead, $user, $request->validate(self::rules()));

        return $this->response_success(RecommendationFeedback::answersFor($lead));
    }

    /** A product, an answer, an optional reason when not interested, and an optional note. Shared with the mobile endpoint. */
    public static function rules(): array
    {
        return [
            'product_id' => 'required|integer|exists:products,id',
            'status'     => ['required', Rule::in(RecommendationFeedback::CHOICES)],
            'reason'     => ['nullable', Rule::in(array_keys(RecommendationFeedback::REASONS))],
            'note'       => 'nullable|string|max:500',
        ];
    }
}
