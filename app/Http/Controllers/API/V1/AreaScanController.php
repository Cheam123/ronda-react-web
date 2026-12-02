<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Models\Leads;
use App\Services\Recommendation\Area\AreaScan;
use Illuminate\Support\Facades\Auth;

/**
 * "Scan surroundings" on the outlet page: looks up what is around the
 * outlet's pin on Amazon Location again, when someone asks for it. JSON
 * endpoint the outlet page calls with axios. Anyone who can open the outlet
 * can scan it (a rep: their own outlets). The rules live in AreaScan, shared
 * with the phone.
 */
class AreaScanController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function store(AreaScan $scan, $id)
    {
        $user = Auth::guard('web')->user();
        abort_unless($user->can('view_lead'), 403);

        $lead   = Leads::visibleTo($user)->findOrFail($id);
        $result = $scan->requested($lead, $user->id);

        if (!$result['ok']) {
            return response()->json(['status' => 'error', 'message' => $result['message']], $result['status']);
        }

        return $this->response_success(['area' => $result['area']], $result['message']);
    }
}
