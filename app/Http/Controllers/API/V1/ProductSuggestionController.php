<?php

namespace App\Http\Controllers\API\V1;

use App\Console\Commands\CheckProductSuggestions;
use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\SuggestionVersion;
use App\Services\Recommendation\ProductCheck;
use App\Services\Recommendation\SuggestionPerformance;
use App\Support\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Admin > Products > Suggestion performance and Suggestion settings: how the
 * product suggestions are doing, and the settings they are worked out with.
 * The suggestions never change their own settings; an admin does, here, and
 * every save is a new version with a note saying why.
 */
class ProductSuggestionController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /** The funnel, the rates, why products are turned down, what needs improvement, and the offline check. */
    public function performance(Request $request, SuggestionPerformance $performance)
    {
        if (!Auth::guard('web')->user()->can('manage_product')) {
            return $this->accessError();
        }

        $categories = Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->orderBy('category')->pluck('category')->all();

        $filters = [
            'version'  => $request->filled('version') ? (int) $request->get('version') : null,
            'category' => in_array($request->get('category'), $categories, true) ? $request->get('category') : null,
            'type'     => $request->filled('type') ? (int) $request->get('type') : null,
        ];

        $types = Helper::getBusinessCategoryListing();

        return Inertia::render('Products/Suggestions', [
            'report'  => $performance->report($filters),
            'check'   => CheckProductSuggestions::lastResult(),
            'version' => $this->versionSummary(SuggestionVersion::current()),
            'filters' => array_map(fn ($value) => $value === null ? '' : (string) $value, $filters),
            'options' => [
                'versions' => SuggestionVersion::query()->orderByDesc('id')->get(['id', 'note'])
                    ->map(fn (SuggestionVersion $version) => ['value' => $version->id, 'label' => 'Version ' . $version->number() . ': ' . $version->note])->all(),
                'categories' => array_map(fn (string $category) => ['value' => $category, 'label' => $category], $categories),
                'types'    => array_map(fn (int $id) => ['value' => $id, 'label' => $types[$id]], RecipeController::OUTLET_TYPES),
            ],
        ]);
    }

    /** Runs the offline check again and keeps the result for the page. */
    public function check(ProductCheck $check)
    {
        if (!Auth::guard('web')->user()->can('manage_product')) {
            return $this->accessError();
        }

        CheckProductSuggestions::save($check->run());

        return redirect()->back();
    }

    /** The settings in use, and every version before them. */
    public function settings()
    {
        if (!Auth::guard('web')->user()->can('manage_product')) {
            return $this->accessError();
        }

        $current = SuggestionVersion::current();

        return Inertia::render('Products/SuggestionSettings', [
            'settings' => [
                'weights'     => (array) $current->setting('weights'),
                'min_score'   => (float) $current->setting('min_score'),
                'limit'       => (int) $current->setting('limit'),
                'window_days' => (int) $current->setting('window_days'),
            ],
            'version'  => $this->versionSummary($current),
            'versions' => SuggestionVersion::query()->with('createdBy:id,name')->orderByDesc('id')->get()
                ->map(fn (SuggestionVersion $version) => $this->versionSummary($version))->all(),
            'check'    => CheckProductSuggestions::lastResult(),
            'options'  => [
                'parts' => Options::fromMap(SuggestionVersion::PARTS),
            ],
        ]);
    }

    /** What the offline check gives with draft settings, before they are saved. */
    public function preview(Request $request, ProductCheck $check)
    {
        if (!Auth::guard('web')->user()->can('manage_product')) {
            abort(403);
        }

        $data = $this->validated($request, false);

        return $this->response_success([
            'draft'   => $check->run(null, ['weights' => $data['weights'], 'min_score' => $data['min_score']]),
            'current' => CheckProductSuggestions::lastResult(),
        ]);
    }

    /** Saves the settings as a new version. */
    public function save(Request $request)
    {
        if (!Auth::guard('web')->user()->can('manage_product')) {
            return $this->accessError();
        }

        $data = $this->validated($request, true);

        $version = SuggestionVersion::create([
            'settings'   => [
                'weights'     => $data['weights'],
                'min_score'   => $data['min_score'],
                'limit'       => $data['limit'],
                'window_days' => $data['window_days'],
                'flags'       => SuggestionVersion::current()->setting('flags'),
            ],
            'note'       => trim($data['note']),
            'created_by' => Auth::guard('web')->id(),
        ]);
        SuggestionVersion::forget();

        alert()->success(trans('translation.success'), 'Version ' . $version->number() . ' is in use from now on.')->showConfirmButton()->focusConfirm(true);

        return redirect()->route('product.suggestions.settings');
    }

    private function validated(Request $request, bool $withNote): array
    {
        $rules = [
            'min_score'   => 'required|numeric|min:0|max:1',
            'limit'       => 'required|integer|min:1|max:10',
            'window_days' => 'required|integer|min:7|max:90',
            'weights'     => 'required|array',
        ];
        foreach (array_keys(SuggestionVersion::PARTS) as $part) {
            $rules["weights.{$part}"] = 'required|numeric|min:0|max:100';
        }
        if ($withNote) {
            $rules['note'] = 'required|string|min:3|max:500';
        }

        $data = $request->validate($rules, [
            'note.required' => 'Say why the settings are changing, so the next person knows.',
        ]);

        // Only the known parts, as numbers.
        $data['weights'] = collect(SuggestionVersion::PARTS)->map(fn ($label, $part) => (float) $data['weights'][$part])->all();
        if (array_sum($data['weights']) <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['weights.type' => 'Give at least one part a weight.']);
        }

        return $data;
    }

    private function versionSummary(SuggestionVersion $version): array
    {
        $version->loadMissing('createdBy:id,name');

        return [
            'id'         => $version->id,
            'number'     => $version->number(),
            'note'       => $version->note,
            'by'         => optional($version->createdBy)->name,
            'date_label' => $version->created_at->format('j M Y, g:i A'),
            'current'    => $version->id === SuggestionVersion::current()->id,
            'settings'   => [
                'weights'     => (array) $version->setting('weights'),
                'min_score'   => (float) $version->setting('min_score'),
                'limit'       => (int) $version->setting('limit'),
                'window_days' => (int) $version->setting('window_days'),
            ],
        ];
    }

    private function accessError()
    {
        $response['title']      = trans('translation.access_error');
        $response['message'][0] = trans('translation.access_error_msg');
        $response['message'][1] = trans('translation.check_with_ur_superior');

        return Inertia::render('Errors/CustomError', compact('response'));
    }
}
