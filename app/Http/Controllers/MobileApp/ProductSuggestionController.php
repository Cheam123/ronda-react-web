<?php

namespace App\Http\Controllers\MobileApp;

use App\Http\Controllers\Controller;
use App\Models\Leads;
use App\Services\Recommendation\ProductSuggestions;
use Illuminate\Http\Request;

/** Product suggestions for an outlet in the mobile app, worked out by ProductSuggestions. */
class ProductSuggestionController extends Controller
{
    /**
     * The outlet's product suggestions as they stand now: the first list and
     * "Show more", what they were based on, what would make them closer, the
     * rep's answers so far, and the answers and reasons a rep can give, as the
     * web outlet page gets them. The first list is saved as shown.
     */
    public function index(Request $request, ProductSuggestions $suggestions)
    {
        $id   = $request->input('lead_id');
        $lead = $id ? Leads::visibleTo($request->user())->find($id) : null;
        if (!$lead) {
            return $this->response_failed('We could not find this outlet.');
        }

        return $this->response_success(['suggestions' => $suggestions->forLead($lead, true)], 'Product suggestions retrieved successfully.');
    }
}
