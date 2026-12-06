<?php

namespace App\Http\Controllers\API\V1;

use App\Jobs\FirebaseNotification;
use Illuminate\Http\Request;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

use App\Http\Controllers\Controller;
use App\Http\Requests\LeadRequest;
use App\Helpers\Helper;
use App\Models\Tasks;
use App\Models\Leads;
use App\Models\Recipe;
use App\Models\States;
use App\Models\Cities;
use App\Models\User;
use App\Models\IfeArea;
use App\Models\DocumentUpload;
use App\Repositories\S3ClientRepo;
use App\Jobs\ProfileOutletArea;
use App\Services\Ai\OutletAssistantService;
use App\Services\Menu\MenuScanService;
use App\Services\Recommendation\ProductSuggestions;
use App\Services\FormRecordService;
use App\Http\Resources\DocumentResource;
use App\Http\Resources\Forms\RecordRowResource;
use App\Http\Resources\Leads\LeadListResource;
use App\Http\Resources\Leads\LeadResource;
use App\Http\Resources\Leads\OrderResource;
use App\Http\Resources\Leads\VisitResource;
use App\Http\Resources\Tasks\TaskSummaryResource;
use App\Support\Options;
use Inertia\Inertia;

use Carbon\Carbon;
use Throwable;

class LeadController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        if (!(Auth::guard('web')->user()->can('view_lead') || Auth::guard('web')->user()->can('edit_lead') || Auth::guard('web')->user()->can('create_lead'))) {    
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $user        = Auth::guard('web')->user();
        $lead_detail = Leads::with('assignee','createdBy','tasks','runningTasks','ifearea')->visibleTo($user);

        // One box for the name, shop, mobile or customer ID.
        if ($request->filled('search')) {
            $keyword = '%'.$request->get('search').'%';
            // A number typed as people read it ("012-345 6789") still finds the stored digits.
            $digits = ltrim(preg_replace('/\D/', '', $request->get('search')), '0');
            $lead_detail = $lead_detail->where(function ($q) use ($keyword, $digits) {
                $q->where('name', 'like', $keyword)
                  ->orWhere('business_name', 'like', $keyword)
                  ->orWhere('mobile', 'like', $keyword)
                  ->orWhere('customer_id', 'like', $keyword);
                if (strlen($digits) >= 3) {
                    $q->orWhere('mobile', 'like', '%'.$digits.'%');
                }
            });
        }

        if ($request->get('customer_id') !== NULL) {
            $keyword = $request->get('customer_id');
            $lead_detail = $lead_detail->where('customer_id', $keyword);
        }

        if ($request->get('mobile') !== NULL) {
            $keyword = $request->get('mobile');
            $lead_detail = $lead_detail->where('mobile', 'like', '%'.$keyword.'%');
        }

        if ($request->get('lead_name') !== NULL || $request->get('business_name') !== NULL) {
            $lead_detail = $lead_detail->where(function ($q) use ($request) {
                if ($request->get('lead_name') !== NULL) {
                    $keyword = $request->get('lead_name');
                    $q = $q->where('name', 'like', '%'.$keyword.'%');
                }

                if ($request->get('lead_name') !== NULL && $request->get('business_name') !== NULL) {
                    $keyword2 = $request->get('business_name');
                    $lead_detail = $q->orWhere('business_name', 'like', '%'.$keyword2.'%');
                } else if ($request->get('lead_name') === NULL && $request->get('business_name') !== NULL) {
                    $keyword2 = $request->get('business_name');
                    $lead_detail = $q->where('business_name', 'like', '%'.$keyword2.'%');
                }
            });
        }

        // "none": outlets not yet in an IFE area (the admin dashboard's to-do links here).
        if ($request->get('ifearea') === 'none') {
            $lead_detail = $lead_detail->whereNull('ife_area_id');
        } elseif ($request->get('ifearea') !== NULL) {
            $keyword = $request->get('ifearea');
            $lead_detail = $lead_detail->where('ife_area_id', $keyword);
        }

        // Created between the two dates; either end may be left open.
        if ($request->filled('start')) {
            $lead_detail = $lead_detail->where('created_at', '>=', Carbon::parse($request->get('start'))->startOfDay());
        }
        if ($request->filled('end')) {
            $lead_detail = $lead_detail->where('created_at', '<=', Carbon::parse($request->get('end'))->endOfDay());
        }

        // The tabs count what the other filters leave, customers and prospects apart.
        $all       = (clone $lead_detail)->count();
        $customers = (clone $lead_detail)->whereNotNull('customer_id')->count();
        $counts    = ['all' => $all, 'customers' => $customers, 'prospects' => $all - $customers];

        if ($request->get('has_customerid') == 'Y') {
            $lead_detail = $lead_detail->whereNotNull('customer_id');
        } elseif ($request->get('has_customerid') == 'N') {
            $lead_detail = $lead_detail->whereNull('customer_id');
        }

        $lead_detail = $lead_detail->orderBy('created_at','desc')
                                           ->sortable()
                                           ->paginate(10)
                                           ->withQueryString();

        $ifeareas = IfeArea::get();

        return Inertia::render('Leads/Index', [
            'leads'    => $lead_detail->through(fn (Leads $lead) => LeadListResource::make($lead)->resolve()),
            'ifeAreas' => $this->areaOptions($ifeareas),
            'stats'    => $this->leadStats($user),
            'counts'   => $counts,
            'filters'  => $request->only(['search', 'start', 'end', 'has_customerid', 'ifearea', 'lead_name', 'business_name', 'mobile', 'customer_id']),
        ]);
    }

    /**
     * The figures above the list, over every lead the user can see
     * whatever the filters.
     */
    private function leadStats(User $user): array
    {
        $total     = Leads::visibleTo($user)->count();
        $customers = Leads::visibleTo($user)->whereNotNull('customer_id')->count();

        return [
            'total'     => $total,
            'customers' => $customers,
            'prospects' => $total - $customers,
            'areas'     => Leads::visibleTo($user)->whereNotNull('ife_area_id')->distinct()->count('ife_area_id'),
        ];
    }

    public function view($id)
    {
        if (!Auth::guard('web')->user()->can('view_lead')) { 
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $user           = Auth::guard('web')->user();
        $customerDetail = Leads::with([
                                    'assignee:id,name',
                                    'createdBy:id,name',
                                    'documentUploads',
                                    'visits.createdBy:id,name',
                                    'orders.lines.product',
                                    'orders.createdBy:id,name',
                                ])
                                ->visibleTo($user)
                                ->findOrFail($id);

        $assistant = app(OutletAssistantService::class);
        $menus     = app(MenuScanService::class);

        if ($customerDetail->state_id) {
            $states = States::where('id',$customerDetail->state_id)->get();
        } else {
            $states = States::where('id',0)->get();
        }

        if ($customerDetail->city_id) {
            $cities = Cities::where('id',$customerDetail->city_id)->get();
        } else {
            $cities = Cities::where('id',0)->get();
        }

        $ifeareas    = IfeArea::orderBy('area','asc')->get();

        $customerDetail->loadMissing('tasks.lead', 'tasks.users.user', 'tasks.comments', 'documentUploads.uploadBy');

        return Inertia::render('Leads/Show', $this->formOptions($ifeareas, $states, $cities) + [
            'lead'           => LeadResource::make($customerDetail)->resolve(),
            'documents'      => DocumentResource::collection($customerDetail->documentUploads)->resolve(),
            'tasks'          => TaskSummaryResource::collection($customerDetail->tasks)->resolve(),
            'visits'         => VisitResource::collection($customerDetail->visits)->resolve(),
            'orders'         => OrderResource::collection($customerDetail->orders)->resolve(),
            // The newest confirmed menu scan, and the drinks a row can be named as.
            'menu'           => $menus->forLead($customerDetail),
            'menuDrinks'     => $menus->drinkOptions(),
            // Whether menu photos can be uploaded here: Amazon Textract is set up.
            'menuPhotos'     => \App\Services\Menu\TextractPhotoReader::enabled(),
            // Product suggestions as they stand now, with or without a menu. The
            // first ones are saved as shown, so answers and orders can be traced to them.
            'productSuggestions' => app(ProductSuggestions::class)->forLead($customerDetail, true),
            'brief'          => $assistant->briefPayload($customerDetail),
            'assistant'      => ['available' => $assistant->isAvailable()],
            // "Scan surroundings": only with a live lookup to ask, and a pin to ask about.
            'areaScan'       => \App\Services\Recommendation\Area\AreaScan::flags($customerDetail),
            // The Forms tab: records about this outlet the user may see, and the forms to start one.
            'formRecords'    => RecordRowResource::collection(
                app(FormRecordService::class)->forOutlet($customerDetail, Auth::guard('web')->user())
            )->resolve(),
            'outletForms'    => app(FormRecordService::class)->outletForms(Auth::guard('web')->user())
                ->map(fn ($form) => ['id' => $form->id, 'name' => $form->name])
                ->values(),
        ]);
    }

    public function create()
    {
        if (!Auth::guard('web')->user()->can('create_lead')) { 
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $states      = States::all();
        $cities      = Cities::all();
        $ifeareas    = IfeArea::get();

        return Inertia::render('Leads/Create', $this->formOptions($ifeareas, $states, $cities) + [
            'today' => now()->toDateString(),
        ]);
    }

    public function store(LeadRequest $request)
    {
        if (!Auth::guard('web')->user()->can('create_lead')) { 
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $validatedData = $request->validated();

        DB::beginTransaction();
        try {
            $remark = $validatedData['remark'] ?? '';
            // $remark = self::turnUrlIntoHyperlink($remark); // only apply to ckeditor

            $lead_detail = new Leads();
            $lead_detail->receiving_date    = $validatedData['receive_date'];
            $lead_detail->business_name     = $validatedData['business_name'];
            $lead_detail->customer_id       = $validatedData['customer_id'];
            $lead_detail->name              = isset($validatedData['name']) ? ($validatedData['name']) : NULL;
            $lead_detail->belong_to         = Auth::guard('web')->user()->id;
            $lead_detail->assign_to         = NULL;
            $lead_detail->source            = isset($validatedData['leadsource']) ? $validatedData['leadsource'] : NULL;
            $lead_detail->business_category = isset($validatedData['businesscat']) ? $validatedData['businesscat'] : NULL;
            $lead_detail->mobile            = $validatedData['mobile'];
            $lead_detail->email             = isset($validatedData['email']) ? $validatedData['email'] : NULL;
            $lead_detail->address           = isset($validatedData['address']) ? $validatedData['address'] : NULL;
            $lead_detail->state_id          = isset($validatedData['state_id']) ? $validatedData['state_id'] : NULL;
            $lead_detail->city_id           = isset($validatedData['city_id']) ? $validatedData['city_id'] : NULL;
            $lead_detail->postcode          = isset($validatedData['postcode']) ? $validatedData['postcode'] : NULL;
            $lead_detail->ife_area_id       = isset($validatedData['ifearea']) ? $validatedData['ifearea'] : NULL;
            $lead_detail->remark            = isset($validatedData['remark']) ? $remark : NULL;

            if ($error = $this->applyOutletProfile($lead_detail, $validatedData, $request)) {
                DB::rollBack();
                return redirect()->back()->withErrors(['gps' => $error])->withInput();
            }

            $lead_detail->save();

            if (null !== $request->file('file')) {
                $this->upload($request, $lead_detail->id);
            }

            DB::commit();

            ProfileOutletArea::dispatchSoon($lead_detail->id);

            $runJobFirebase = (new FirebaseNotification($lead_detail->id, 'lead', '0'));
            dispatch($runJobFirebase);
        } catch (Throwable $e) {

            DB::rollBack();
            alert()->error('Oops...', $e->getMessage())->showConfirmButton()->focusConfirm(true);
            return redirect()->back()->with('error', $e->getMessage());
        
        } catch (\Exception $f) {

            DB::rollBack();
            alert()->error('Oops...', $f->getMessage())->showConfirmButton()->focusConfirm(true);
            return redirect()->back()->with('error', $f->getMessage());
        }
        
        alert()->success(trans('translation.success'), trans('translation.successfully_create'))->iconHtml('<i class="far fa-thumbs-up"></i>')->showConfirmButton()->focusConfirm(true);
        return redirect()->route('lead.index')->with('success', trans('translation.create_success'));
    }

    public function edit($id)
    {
        if (!Auth::guard('web')->user()->can('edit_lead')) { 
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $customerDetail = Leads::visibleTo(Auth::guard('web')->user())->findOrFail($id);

        $states = Cache::rememberForever('states', function () {
            return States::get();
        });

        $cities = Cache::rememberForever('cities', function () {
            return Cities::get();
        });

        $ifeareas    = IfeArea::get();

        return Inertia::render('Leads/Edit', $this->formOptions($ifeareas, $states, $cities) + [
            'lead'      => LeadResource::make($customerDetail)->resolve(),
            'documents' => DocumentResource::collection($customerDetail->documentUploads()->with('uploadBy')->get())->resolve(),
            'today'     => now()->toDateString(),
        ]);
    }
    
    public function update(LeadRequest $request)
    {
        if (!Auth::guard('web')->user()->can('edit_lead')) { 
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $validatedData = $request->validated();

        DB::beginTransaction();
        try {

            $remark = $validatedData['remark'] ?? '';
            // $remark = self::turnUrlIntoHyperlink($remark); // only apply to ckeditor

            $lead_detail = Leads::visibleTo(Auth::guard('web')->user())->where('id', $validatedData['id'])->lockForUpdate()->firstOrFail();
            $lead_detail->receiving_date    = $validatedData['receive_date'];
            $lead_detail->business_name     = $validatedData['business_name'];
            $lead_detail->customer_id       = $validatedData['customer_id'];
            $lead_detail->name              = isset($validatedData['name']) ? ($validatedData['name']) : NULL;
            $lead_detail->mobile            = $validatedData['mobile'];
            $lead_detail->email             = isset($validatedData['email']) ? $validatedData['email'] : NULL;
            $lead_detail->source            = isset($validatedData['leadsource']) ? $validatedData['leadsource'] : NULL;
            $lead_detail->business_category = isset($validatedData['businesscat']) ? $validatedData['businesscat'] : NULL;
            $lead_detail->address           = isset($validatedData['address']) ? $validatedData['address'] : NULL;
            $lead_detail->state_id          = isset($validatedData['state_id']) ? $validatedData['state_id'] : NULL;
            $lead_detail->city_id           = isset($validatedData['city_id']) ? $validatedData['city_id'] : NULL;
            $lead_detail->postcode          = isset($validatedData['postcode']) ? $validatedData['postcode'] : NULL;
            $lead_detail->ife_area_id       = isset($validatedData['ifearea']) ? $validatedData['ifearea'] : NULL;
            $lead_detail->remark            = isset($validatedData['remark']) ? $remark : NULL;

            if ($error = $this->applyOutletProfile($lead_detail, $validatedData, $request)) {
                DB::rollBack();
                return redirect()->back()->withErrors(['gps' => $error])->withInput();
            }

            $lead_detail->save();
            DB::commit();

            $this->profileAreaIfMoved($lead_detail);

            alert()->success(trans('translation.success'), trans('translation.successfully_update'))->iconHtml('<i class="far fa-thumbs-up"></i>')->showConfirmButton()->focusConfirm(true);
            return redirect()->route('lead.index')->with('success', trans('translation.update_success'));

        } catch (Throwable $e) {

            DB::rollBack();
            alert()->error('Oops...', $e->getMessage())->showConfirmButton()->focusConfirm(true);
            return redirect()->back()->with('error', $e->getMessage());
        
        } catch (\Exception $f) {

            DB::rollBack();
            alert()->error('Oops...', $f->getMessage())->showConfirmButton()->focusConfirm(true);
            return redirect()->back()->with('error', $f->getMessage());
        }
    }
    
    public function delete(Request $request)
    {
        if (!Auth::guard('web')->user()->can('edit_lead')) { 
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $id    = $request->id;
        $lead  = Leads::visibleTo(Auth::guard('web')->user())->findOrFail($id);
        $lead->delete();
        return redirect()->route('lead.index')->with('success', trans('translation.delete_success'));

    }

    /**
     * Delete the leads ticked on the list. A lead with work still open
     * (New .. KIV) is kept, as the list's own delete button is hidden for it.
     */
    public function deleteMany(Request $request)
    {
        if (!Auth::guard('web')->user()->can('edit_lead')) {
            $response['title']      = trans('translation.access_error');
            $response['message'][0] = trans('translation.access_error_msg');
            $response['message'][1] = trans('translation.check_with_ur_superior');
            return Inertia::render('Errors/CustomError', compact('response'));
        }

        $ids = $request->validate([
            'ids'   => ['required', 'array', 'max:100'],
            'ids.*' => ['integer'],
        ])['ids'];

        [$deletable, $kept] = Leads::visibleTo(Auth::guard('web')->user())
            ->with('tasks')
            ->whereIn('id', $ids)
            ->get()
            ->partition(fn (Leads $lead) => $lead->tasks->whereIn('status', [1, 2, 3, 4, 5, 6])->isEmpty());

        if ($deletable->isEmpty()) {
            return redirect()->back()->with('error', 'None of those outlets can be deleted: each still has an open task.');
        }

        DB::transaction(fn () => $deletable->each->delete());

        $message = trans_choice('Deleted :count outlet.|Deleted :count outlets.', $deletable->count());
        if ($kept->isNotEmpty()) {
            $message .= ' '.trans_choice(':count was kept because it has an open task.|:count were kept because they have open tasks.', $kept->count());
        }

        return redirect()->back()->with('success', $message);
    }

    public function fileStore(Request $request)
    {
        try {
            $data = $this->upload($request,$request->leadid);

        } catch (Throwable $e) {

            DB::rollBack();
            Log::info('Upload document process fail due to exceptional throwable : '. $e->getMessage());
            alert()->error('Upload document process fail due to exceptional throwable : ', $e->getMessage())->showConfirmButton()->focusConfirm(true);
            return redirect()->back()->with('error', $e->getMessage());
        
        } catch (\Exception $f) {

            DB::rollBack();
            Log::info('Upload document fail due to exceptional : '. $f->getMessage());
            alert()->error('Upload document fail due to exceptional : ', $f->getMessage())->showConfirmButton()->focusConfirm(true);
            return redirect()->back()->with('error', $f->getMessage());
        }

        return redirect()->back();
    }

    public function download(Request $request)
    {
        $documentUpload = DocumentUpload::where('id', $request->input('doc_id'))->first();
        if ($documentUpload) {
            ob_end_clean();
            return Storage::download($documentUpload->file_path.'/'.$documentUpload->filename);
        }
    }

    public function deleteDocument(Request $request)
    {
        $documentUpload = DocumentUpload::where('id', $request->input('doc_id'))->first();
        if ($documentUpload) {
            if (S3ClientRepo::IsExisted($documentUpload->file_path, $documentUpload->filename)) {
                S3ClientRepo::Delete($documentUpload->file_path, $documentUpload->filename);
            }
            $documentUpload->delete();
        }
       
        return redirect()->back();
    }

    /**
     * Dropdown options for the lead form.
     */
    private function formOptions($ifeareas, $states, $cities): array
    {
        return [
            'ifeAreas'           => $this->areaOptions($ifeareas),
            'states'             => Options::fromCollection($states),
            'cities'             => collect($cities)->map(fn ($city) => [
                'value'    => $city->id,
                'label'    => $city->name,
                'state_id' => $city->state_id,
            ])->values()->all(),
            'sources'            => Options::fromMap(Helper::getLeadSourceListing()),
            'businessCategories' => Options::fromMap(Helper::getBusinessCategoryListing()),
            'sizeBands'          => Options::fromMap(Leads::SIZE_BANDS),
            'customerGroups'     => Options::fromMap(config('ife.recommendation.customer_groups', [])),
            'drinkKinds'         => Options::fromMap(Recipe::CATEGORIES),
            'goals'              => Options::fromMap(Leads::GOALS),
            'segments'           => Options::fromMap(Leads::SEGMENTS),
        ];
    }

    /**
     * IFE areas as options, with their descriptions for the area listing.
     */
    private function areaOptions($ifeareas): array
    {
        return collect($ifeareas)->map(fn (IfeArea $area) => [
            'value'       => $area->id,
            'label'       => $area->area,
            'description' => $area->description,
        ])->values()->all();
    }

    /**
     * Size band, seats, segment, the outlet's needs and the captured location.
     *
     * @return string|null the location's validation error
     */
    private function applyOutletProfile(Leads $lead, array $validatedData, Request $request): ?string
    {
        $lead->size_band = $validatedData['size_band'] ?? NULL;
        $lead->seats     = isset($validatedData['seats']) && $validatedData['seats'] !== '' ? (int) $validatedData['seats'] : NULL;
        $lead->segment   = $validatedData['segment'] ?? NULL;

        if (array_key_exists('is_halal', $validatedData)) {
            $lead->is_halal = $validatedData['is_halal'];
        }

        $lead->applyNeeds($validatedData);

        // The form always posts the field (prefilled with the saved stamp),
        // so an empty value really means "no location".
        if ($request->has('gps') && ($error = $lead->applyLocationStamp($request->input('gps')))) {
            return $error;
        }

        return null;
    }

    /** After a save: a moved outlet gets its area worked out again. */
    private function profileAreaIfMoved(Leads $lead): void
    {
        if ($lead->wasChanged(['latitude', 'longitude'])) {
            ProfileOutletArea::dispatchSoon($lead->id);
        }
    }

    private function upload(Request $request, $lead_id)
    {
        $files = $request->file('file');
        
        foreach($files as $file) {
            $oriname     = str_replace(' ','_', explode('.',$file->getClientOriginalName())[0]);
            $lead        = Leads::findOrFail($lead_id);
            $filename    = "{$oriname}_{$lead->id}_".time().".{$file->extension()}";
            $path        = "lead/{$lead->id}";

            Storage::putFileAs($path, new File($file), $filename);

            $documentUpload = new DocumentUpload;
            $documentUpload->lead_id         = $lead->id;
            $documentUpload->task_id         = NULL;
            $documentUpload->task_comment_id = NULL;
            $documentUpload->upload_by       = Auth::guard('web')->user()->id;
            $documentUpload->filename        = $filename;
            $documentUpload->size            = Storage::size("{$path}/{$filename}");
            $documentUpload->mime_type       = $file->getMimeType();
            $documentUpload->save();
        }        
    }

    public function turnUrlIntoHyperlink($string)
    {
        //The Regular Expression filter
        $reg_exUrl = "/(?i)\b((?:https?:\/\/|www\d{0,3}[.]|[a-z0-9.\-]+[.][a-z]{2,4}\/)(?:[^\s()<>]+|\(([^\s()<>]+|(\([^\s()<>]+\)))*\))+(?:\(([^\s()<>]+|(\([^\s()<>]+\)))*\)|[^\s`!()\[\]{};:'\".,<>?«»“”‘’]))/";
        $replace = '';

        // Check if there is a url in the text
        if(preg_match_all($reg_exUrl, $string, $url)) {
            // Loop through all matches
            foreach($url[0] as $key => $newLinks){
    
                if(strstr( $newLinks, ":" ) === false){
                    $url = 'https://'.$newLinks;
                }else{
                    $url = $newLinks;
                }
    
                // Create Search and Replace strings
                $replace .= '<a href="'.$url.'" target="_blank">'.$url.'</a>,';
                $newLinks = '/'.preg_quote($newLinks, '/').'/';
                $string = preg_replace($newLinks, '{'.$key.'}', $string, 1);
    
            }
            $arr_replace = explode(',', $replace);
            foreach ($arr_replace as $key => $link) {
                $string = str_replace('{'.$key.'}', $link, $string);
            }
        }
    
        //Return result
        return $string;
    }
}
