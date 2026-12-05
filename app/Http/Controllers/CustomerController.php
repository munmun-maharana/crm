<?php

namespace App\Http\Controllers;

use App\Models\CrmField;
use App\Models\Customer;
use App\Models\CustomerActivity;
use App\Models\InventoryItem;
use App\Models\InventoryType;
use App\Models\NoteTemplate;
use App\Models\OperationSetting;
use App\Models\Pincode;
use App\Models\WhatsappSetting;
use App\Models\User;
use App\Services\CrmFieldService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function __construct(private CrmFieldService $fields) {}

    public function index(Request $request): View
    {
        abort_unless($request->user()->canAccessCrm(), 403);

        return $this->listing($request, 'crm');
    }

    public function callCrm(Request $request): View
    {
        abort_unless($request->user()->canAccessCallCrm(), 403);

        return $this->listing($request, 'call_crm');
    }

    public function operations(Request $request): View
    {
        abort_unless($request->user()->canAccessOperations(), 403);

        return $this->listing($request, 'operations');
    }

    public function booking(Request $request): View
    {
        abort_unless($request->user()->canAccessBooking(), 403);

        return $this->listing($request, 'booking');
    }

    private function listing(Request $request, string $pipeline): View
    {
        $q = $request->string('q')->toString();
        $status = $request->string('status')->toString();
        $filter = $request->string('filter')->toString();
        $assignedTo = $request->integer('assigned_to') ?: null;
        $area = trim($request->string('area')->toString());
        $routeFilter = trim($request->string('route')->toString());
        $productPending = $request->integer('product_pending') ?: null;
        $listRoute = match ($pipeline) {
            'operations' => 'operations.index',
            'call_crm' => 'call-crm.index',
            'booking' => 'booking.index',
            default => 'customers.index',
        };

        if ($filter === 'interested' && $status === '') {
            $status = 'interested';
        }

        $rawSort = strtolower($request->string('date_sort')->toString());
        $dateSort = in_array($rawSort, ['asc', 'latest_id'], true) ? $rawSort : 'desc';

        $customers = $this->mappedCustomers($request)
            ->inPipeline($pipeline)
            ->with(['assignee', 'products'])
            ->when($q, fn ($query) => $query->where(function ($inner) use ($q) {
                $inner->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('company', 'like', "%{$q}%")
                    ->orWhere('city', 'like', "%{$q}%")
                    ->orWhere('meta->area', 'like', "%{$q}%")
                    ->orWhere('meta->pincode', 'like', "%{$q}%");
            }))
            ->when($request->user()->canSeeAllRecords() && $assignedTo, fn ($query) => $query->where('assigned_to', $assignedTo))
            ->when($area !== '', function ($query) use ($area) {
                $query->where(function ($sub) use ($area) {
                    $sub->where('meta->area', $area)
                        ->orWhere('meta->area', 'like', "%{$area}%");
                });
            })
            ->when($routeFilter !== '', function ($query) use ($routeFilter) {
                $query->where(function ($sub) use ($routeFilter) {
                    $sub->where('city', $routeFilter)
                        ->orWhere('city', 'like', "%{$routeFilter}%")
                        ->orWhere('meta->route', $routeFilter)
                        ->orWhere('meta->route', 'like', "%{$routeFilter}%");
                });
            })
            ->when($filter === 'follow_up_today', function ($query) {
                $query->where('follow_up', true)
                    ->whereDate('follow_up_at', today())
                    ->orderByRaw('CASE WHEN follow_up_has_time = 1 THEN 0 ELSE 1 END')
                    ->orderBy('follow_up_at');
            })
            ->when($filter !== 'follow_up_today' && $status, function ($query) use ($status) {
                $query->where(function ($sub) use ($status) {
                    $sub->where('status', $status)
                        ->orWhere('status', str_replace(' ', '-', $status))
                        ->orWhere('status', str_replace('-', ' ', $status));
                });
            })
            ->when($productPending, function ($query) use ($productPending) {
                $query->whereDoesntHave('products', fn ($p) => $p->where('products.id', $productPending))
                    ->where(function ($sub) use ($productPending) {
                        $sub->whereNull('meta->product_ids')
                            ->orWhere(function ($inner) use ($productPending) {
                                $inner->whereJsonDoesntContain('meta->product_ids', (int) $productPending)
                                      ->whereJsonDoesntContain('meta->product_ids', (string) $productPending);
                            });
                    });
            })
            ->when($filter !== 'follow_up_today', function ($query) use ($dateSort) {
                if ($dateSort === 'latest_id') {
                    $query->orderByDesc('id');
                } elseif ($dateSort === 'asc') {
                    $query->orderByRaw('COALESCE(follow_up_at, created_at) ASC, id ASC');
                } else {
                    $todayEnd = now()->endOfDay()->toDateTimeString();
                    $query->orderByRaw(
                        "CASE WHEN COALESCE(follow_up_at, created_at) <= ? THEN 0 ELSE 1 END ASC, " .
                        "CASE WHEN COALESCE(follow_up_at, created_at) <= ? THEN COALESCE(follow_up_at, created_at) END DESC, " .
                        "CASE WHEN COALESCE(follow_up_at, created_at) > ? THEN COALESCE(follow_up_at, created_at) END ASC, id DESC",
                        [$todayEnd, $todayEnd, $todayEnd]
                    );
                }
            })
            ->paginate(15)
            ->withQueryString();

        $agents = User::orderBy('name')->get(['id', 'name']);
        $formFields = $this->formFieldsFor($request, $pipeline);
        $tableFields = $this->fields->tableFields($pipeline);
        $excelFields = $this->fields->excelFields($pipeline);

        $statusField = CrmField::inPipeline($pipeline)->where('key', 'status')->first();
        $statusOptions = ! empty($statusField?->options)
            ? $statusField->options
            : ['new', 'interested', 'contacted', 'converted', 'lost', 'request'];

        // Status cards (status-wise counts like dashboard)
        $countQuery = $this->mappedCustomers($request)->inPipeline($pipeline);
        if ($area !== '') {
            $countQuery->where(function ($sub) use ($area) {
                $sub->where('meta->area', $area)
                    ->orWhere('meta->area', 'like', "%{$area}%");
            });
        }
        if ($routeFilter !== '') {
            $countQuery->where(function ($sub) use ($routeFilter) {
                $sub->where('city', $routeFilter)
                    ->orWhere('city', 'like', "%{$routeFilter}%")
                    ->orWhere('meta->route', $routeFilter)
                    ->orWhere('meta->route', 'like', "%{$routeFilter}%");
            });
        }
        if ($assignedTo && $request->user()->canSeeAllRecords() && $pipeline !== 'call_crm') {
            $countQuery->where('assigned_to', $assignedTo);
        }

        $allLeadsCount = (clone $countQuery)->count();
        $todayFollowUpCount = (clone $countQuery)->where('follow_up', true)->whereDate('follow_up_at', Carbon::today())->count();

        $normalize = fn ($s) => strtolower(trim(str_replace(['_', '-'], ' ', (string) $s)));

        $rawStatusCounts = (clone $countQuery)
            ->whereNotNull('status')
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $normalizedCounts = [];
        foreach ($rawStatusCounts as $st => $cnt) {
            $norm = $normalize($st);
            if ($norm !== '') {
                $normalizedCounts[$norm] = ($normalizedCounts[$norm] ?? 0) + (int) $cnt;
            }
        }

        $statuses = $statusOptions;
        $configuredNormalized = array_map($normalize, $statuses);
        foreach ($rawStatusCounts as $dbStatus => $cnt) {
            $dbNorm = $normalize($dbStatus);
            if ($dbNorm !== '' && ! in_array($dbNorm, $configuredNormalized, true)) {
                $statuses[] = ucwords(str_replace(['_', '-'], ' ', (string) $dbStatus));
                $configuredNormalized[] = $dbNorm;
            }
        }

        $tones = ['sky', 'teal', 'amber', 'emerald', 'rose', 'indigo', 'violet', 'orange', 'cyan', 'slate'];

        $statusCards = [
            [
                'label' => 'Total',
                'value' => $allLeadsCount,
                'tone' => 'indigo',
                'active' => $status === '' && $filter !== 'follow_up_today',
                'url' => route($listRoute, array_filter([
                    'q' => $q ?: null,
                    'area' => $area ?: null,
                    'assigned_to' => $assignedTo ?: null,
                    'product_pending' => $productPending ?: null,
                ])),
            ],
            [
                'label' => 'Today Follow-up',
                'value' => $todayFollowUpCount,
                'tone' => 'orange',
                'active' => $filter === 'follow_up_today',
                'url' => route($listRoute, array_filter([
                    'q' => $q ?: null,
                    'area' => $area ?: null,
                    'assigned_to' => $assignedTo ?: null,
                    'product_pending' => $productPending ?: null,
                    'filter' => $filter === 'follow_up_today' ? null : 'follow_up_today',
                ])),
            ],
        ];

        foreach (array_values($statuses) as $i => $st) {
            $norm = $normalize($st);
            $isActive = $status !== '' && $filter !== 'follow_up_today' && $normalize($status) === $norm;
            $statusCards[] = [
                'label' => ucwords(str_replace(['_', '-'], ' ', (string) $st)),
                'value' => (int) ($normalizedCounts[$norm] ?? 0),
                'tone' => $tones[$i % count($tones)],
                'active' => $isActive,
                'url' => route($listRoute, array_filter([
                    'q' => $q ?: null,
                    'area' => $area ?: null,
                    'assigned_to' => $assignedTo ?: null,
                    'product_pending' => $productPending ?: null,
                    'status' => $isActive ? null : $st,
                ])),
            ];
        }

        $showProductsForPipeline = in_array($pipeline, ['call_crm', 'booking'], true);
        $allActiveProducts = $showProductsForPipeline
            ? \App\Models\Product::active()->ordered()->get()
            : collect();
        $productCards = [];
        if ($showProductsForPipeline && $allActiveProducts->isNotEmpty()) {
            foreach ($allActiveProducts as $prod) {
                $checkedCount = (clone $countQuery)->where(function ($sub) use ($prod) {
                    $sub->whereHas('products', fn ($p) => $p->where('products.id', $prod->id))
                        ->orWhereJsonContains('meta->product_ids', (int) $prod->id)
                        ->orWhereJsonContains('meta->product_ids', (string) $prod->id);
                })->count();
                $pendingCount = max(0, $allLeadsCount - $checkedCount);
                $isActive = ($productPending === (int) $prod->id);

                $productCards[] = [
                    'id' => $prod->id,
                    'label' => $prod->short_name ?: $prod->name,
                    'full_name' => $prod->name,
                    'code' => $prod->code,
                    'total_count' => $allLeadsCount,
                    'checked_count' => $checkedCount,
                    'pending_count' => $pendingCount,
                    'active' => $isActive,
                    'url' => route($listRoute, array_filter([
                        'q' => $q ?: null,
                        'area' => $area ?: null,
                        'assigned_to' => $assignedTo ?: null,
                        'status' => $status ?: null,
                        'filter' => $filter ?: null,
                        'product_pending' => $isActive ? null : $prod->id,
                    ])),
                ];
            }
        }

        $pincodeDirectory = $this->getPincodeDirectory();

        $areaOptions = [];
        $routeOptions = [];
        if ($pipeline === 'call_crm') {
            $pincodeAreas = collect();
            if (Schema::hasTable('pincodes')) {
                try {
                    $pincodeAreas = Pincode::whereNotNull('area')->where('area', '!=', '')->pluck('area');
                } catch (\Throwable $e) {}
            }
            $customerAreas = Customer::where('pipeline', 'call_crm')
                ->whereNotNull('meta')
                ->get(['id', 'meta'])
                ->map(fn ($c) => data_get($c->meta, 'area'))
                ->filter();
            $areaOptions = $pincodeAreas->merge($customerAreas)
                ->map(fn ($a) => trim((string) $a))
                ->filter()
                ->unique()
                ->sort()
                ->values()
                ->all();

            $routeField = CrmField::inPipeline('call_crm')->ordered()->get()->first(function ($f) {
                return str_contains(strtolower((string) $f->key), 'route')
                    || str_contains(strtolower((string) $f->label), 'route');
            });
            $configuredRoutes = collect($routeField?->options ?? []);
            $cityRoutes = Customer::where('pipeline', 'call_crm')
                ->whereNotNull('city')
                ->where('city', '!=', '')
                ->pluck('city');
            $metaRoutes = Customer::where('pipeline', 'call_crm')
                ->whereNotNull('meta')
                ->get(['id', 'meta'])
                ->map(fn ($c) => data_get($c->meta, 'route'))
                ->filter();
            $routeOptions = $configuredRoutes->merge($cityRoutes)->merge($metaRoutes)
                ->map(fn ($r) => trim((string) $r))
                ->filter()
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        $opsAnalytics = null;
        if ($pipeline === 'operations') {
            $opsMonthInput = trim($request->string('ops_month')->toString());
            try {
                $selectedMonthStart = preg_match('/^\d{4}-\d{2}$/', $opsMonthInput)
                    ? \Carbon\Carbon::createFromFormat('Y-m', $opsMonthInput)->startOfMonth()
                    : now()->startOfMonth();
            } catch (\Throwable) {
                $selectedMonthStart = now()->startOfMonth();
            }
            $lastMonthStart = $selectedMonthStart->copy()->subMonthNoOverflow()->startOfMonth();
            $thisMonthKey = now()->format('Y-m');
            $lastMonthKey = $selectedMonthStart->copy()->subMonthNoOverflow()->format('Y-m');
            $prevRealMonthKey = now()->subMonthNoOverflow()->format('Y-m');

            // Build 6-month window ending at selectedMonthStart (includes Last Month & Selected Month)
            $trendMonths = [];
            for ($i = 5; $i >= 0; $i--) {
                $m = $selectedMonthStart->copy()->subMonthsNoOverflow($i);
                $trendMonths[$m->format('Y-m')] = [
                    'key' => $m->format('Y-m'),
                    'label' => $m->format('M Y'),
                    'total' => 0,
                    'success' => 0,
                    'cancelled' => 0,
                    'revenue' => 0.0,
                ];
            }

            $rangeStart = $selectedMonthStart->copy()->subMonthsNoOverflow(5)->startOfMonth();
            $rangeEnd = $selectedMonthStart->copy()->endOfMonth();

            $opsRecords = $this->mappedCustomers($request)
                ->inPipeline('operations')
                ->whereRaw('COALESCE(follow_up_at, created_at) BETWEEN ? AND ?', [$rangeStart->toDateTimeString(), $rangeEnd->toDateTimeString()])
                ->get(['id', 'status', 'follow_up_at', 'created_at', 'meta', 'source_customer_id']);

            $slotIds = $opsRecords->map(fn ($r) => (int) data_get($r->meta, 'booking_slot_id', 0))->filter()->unique()->values()->all();
            $slotsById = ! empty($slotIds)
                ? \App\Models\BookingSlot::whereIn('id', $slotIds)->get(['id', 'selling_price', 'mrp'])->keyBy('id')
                : collect();

            foreach ($opsRecords as $rec) {
                $dt = $rec->follow_up_at ?? $rec->created_at;
                if (! $dt) {
                    continue;
                }
                $mKey = $dt->format('Y-m');
                if (! isset($trendMonths[$mKey])) {
                    continue;
                }

                $trendMonths[$mKey]['total']++;
                $stLower = strtolower(trim((string) $rec->status));
                $isSuccess = in_array($stLower, ['success', 'wash success', 'completed', 'converted'], true);
                $isCancelled = in_array($stLower, ['cancel', 'cancelled', 'canceled', 'lost'], true);

                if ($isSuccess) {
                    $trendMonths[$mKey]['success']++;
                } elseif ($isCancelled) {
                    $trendMonths[$mKey]['cancelled']++;
                }

                if (! $isCancelled) {
                    $mrpVal = $rec->fieldValue('mrp') ?? $rec->fieldValue('mrp_price');
                    if (($mrpVal === null || $mrpVal === '') && ($slotId = (int) data_get($rec->meta, 'booking_slot_id', 0))) {
                        $slotRow = $slotsById->get($slotId);
                        if ($slotRow && $slotRow->mrp !== null) {
                            $mrpVal = $slotRow->mrp;
                        }
                    }
                    $cleanMrp = preg_replace('/[^0-9.\-]/', '', (string) ($mrpVal ?? ''));
                    $trendMonths[$mKey]['revenue'] += (float) (is_numeric($cleanMrp) ? $cleanMrp : 0);
                }
            }

            $selectedKey = $selectedMonthStart->format('Y-m');
            $selectedStats = $trendMonths[$selectedKey] ?? ['label' => $selectedMonthStart->format('M Y'), 'total' => 0, 'success' => 0, 'cancelled' => 0, 'revenue' => 0.0];
            $lastStats = $trendMonths[$lastMonthKey] ?? ['label' => $lastMonthStart->format('M Y'), 'total' => 0, 'success' => 0, 'cancelled' => 0, 'revenue' => 0.0];

            $opsAnalytics = [
                'selected_month' => $selectedKey,
                'this_month_key' => $thisMonthKey,
                'prev_real_month_key' => $prevRealMonthKey,
                'selected' => $selectedStats,
                'last' => $lastStats,
                'labels' => array_values(array_map(fn ($m) => $m['label'], $trendMonths)),
                'totals' => array_values(array_map(fn ($m) => $m['total'], $trendMonths)),
                'success' => array_values(array_map(fn ($m) => $m['success'], $trendMonths)),
                'cancelled' => array_values(array_map(fn ($m) => $m['cancelled'], $trendMonths)),
                'revenue' => array_values(array_map(fn ($m) => round($m['revenue'], 2), $trendMonths)),
            ];
        }

        return view('customers.index', compact(
            'customers', 'agents', 'q', 'status', 'filter', 'assignedTo', 'area', 'areaOptions', 'routeFilter', 'routeOptions', 'pincodeDirectory', 'formFields', 'tableFields', 'excelFields', 'pipeline', 'listRoute', 'statusOptions', 'statusCards', 'allActiveProducts', 'productCards', 'productPending', 'opsAnalytics', 'dateSort'
        ));
    }

    public function requests(Request $request): View
    {
        abort_unless($request->user()->canAccessCrm(), 403);
        $rawSort = strtolower($request->string('date_sort')->toString());
        $dateSort = in_array($rawSort, ['asc', 'latest_id'], true) ? $rawSort : 'desc';

        $customers = $this->mappedCustomers($request)
            ->inPipeline('crm')
            ->with('assignee')
            ->whereIn('status', ['interested', 'request'])
            ->latest()
            ->paginate(15);

        return view('requests.index', compact('customers'));
    }

    public function convertSource(Request $request, Customer $customer): JsonResponse
    {
        $this->authorizeMapped($request, $customer);
        abort_unless($request->user()->canAccessCrm(), 403);

        $name = trim((string) $request->input('name', $customer->name)) ?: $customer->name;
        $phone = trim((string) $request->input('phone', $customer->phone ?? ''));
        $source = trim((string) $request->input('source', ''));
        $dateInput = trim((string) $request->input('date', ''));

        if ($source === '') {
            return response()->json(['ok' => false, 'message' => 'Please select a Source.'], 422);
        }

        try {
            $parsedDate = $dateInput !== '' ? \Carbon\Carbon::parse($dateInput) : now();
        } catch (\Throwable) {
            $parsedDate = now();
        }
        $dateYmd = $parsedDate->toDateString();

        $sourceField = CrmField::inPipeline('crm')->where('key', 'source')->first()
            ?: CrmField::inPipeline('crm')->ordered()->get()->first(function ($f) {
                return str_contains(strtolower((string) $f->key), 'source')
                    || str_contains(strtolower((string) $f->label), 'source');
            });
        $sourceKey = $sourceField?->key ?: 'source';

        $phoneField = CrmField::inPipeline('crm')->where('key', 'phone')->first()
            ?: CrmField::inPipeline('crm')->ordered()->get()->first(function ($f) {
                return $f->type === 'phone'
                    || str_contains(strtolower((string) $f->key), 'phone')
                    || str_contains(strtolower((string) $f->label), 'phone');
            });
        $phoneKey = $phoneField?->key ?: 'phone';

        $statusField = CrmField::inPipeline('crm')->where('key', 'status')->first();
        $newStatus = collect($statusField?->options ?? [])
            ->first(fn ($o) => strtolower(trim((string) $o)) === 'new') ?: 'New';

        $meta = [
            'source' => $source,
            $sourceKey => $source,
            'date' => $dateYmd,
            'converted_from_id' => $customer->id,
        ];
        if ($phone !== '') {
            $meta[$phoneKey] = $phone;
        }

        $newCustomer = new Customer([
            'pipeline' => 'crm',
            'name' => $name,
            'phone' => $phone !== '' ? $phone : null,
            'source' => $source,
            'status' => $newStatus,
            'assigned_to' => $customer->assigned_to ?: ($request->user()->isAdmin() ? null : $request->user()->id),
            'meta' => $meta,
        ]);
        $newCustomer->created_at = $parsedDate->copy()->setTimeFrom(now());
        $newCustomer->save();

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => 'status',
            'title' => 'Converted to New Lead',
            'body' => "Created new lead (#{$newCustomer->id}) with Source: {$source}, Status: {$newStatus}.",
        ]);

        CustomerActivity::create([
            'customer_id' => $newCustomer->id,
            'user_id' => $request->user()->id,
            'type' => 'system',
            'title' => 'Lead Created (Convert)',
            'body' => "Converted from #{$customer->id} ({$customer->name}) with Source: {$source}.",
        ]);

        return response()->json([
            'ok' => true,
            'new_customer_id' => $newCustomer->id,
            'message' => "New lead #{$newCustomer->id} created with Status: {$newStatus}.",
        ]);
    }

    public function checkPhone(Request $request): JsonResponse
    {
        $raw = trim((string) $request->query('phone', ''));
        $pipeline = trim((string) $request->query('pipeline', 'crm')) ?: 'crm';
        $ignoreId = $request->integer('ignore_id') ?: null;

        $digits = preg_replace('/\D+/', '', $raw);
        if (strlen($digits) < 6) {
            return response()->json(['exists' => false, 'matches' => []]);
        }

        $lastDigits = strlen($digits) >= 10 ? substr($digits, -10) : $digits;

        $matches = Customer::query()
            ->inPipeline($pipeline)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where(function ($q) use ($raw, $lastDigits) {
                $q->where('phone', $raw)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?", ['%' . $lastDigits]);
            })
            ->latest('id')
            ->limit(3)
            ->get(['id', 'name', 'phone', 'status'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name ?: 'Customer',
                'phone' => $c->phone ?: $raw,
                'status' => ucfirst((string) ($c->status ?: 'New')),
            ])
            ->values();

        return response()->json([
            'exists' => $matches->isNotEmpty(),
            'matches' => $matches,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $rawPipeline = (string) $request->input('pipeline', 'crm');
        $pipeline = match ($rawPipeline) {
            'operations' => 'operations',
            'call_crm' => 'call_crm',
            'booking' => 'booking',
            default => 'crm',
        };
        abort_unless(
            match ($pipeline) {
                'operations' => $request->user()->canAccessOperations(),
                'call_crm' => $request->user()->canAccessCallCrm(),
                'booking' => $request->user()->canAccessBooking(),
                default => $request->user()->canAccessCrm(),
            },
            403
        );
        $fields = $this->formFieldsFor($request, $pipeline);
        $request->validate($this->fields->validationRules($fields));
        [$core, $meta] = $this->fields->splitPayload($request, $fields);

        if ($pipeline === 'call_crm') {
            $phone = trim((string) ($core['phone'] ?? data_get($meta, 'phone') ?? data_get($meta, 'phone_no') ?? data_get($meta, 'mobile') ?? ''));
            if ($phone !== '' && Customer::phoneExistsInPipeline($phone, 'call_crm')) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'ok' => false,
                        'message' => "Customer with phone number {$phone} already exists in CALL CRM.",
                    ], 422);
                }

                return back()
                    ->withInput()
                    ->withErrors(['phone' => "Customer with phone number {$phone} already exists in CALL CRM. Record was not added."]);
            }

            // Auto-fill area according to PIN (from Pincode Manager or Postal API)
            $pinVal = trim((string) ($meta['pincode'] ?? $core['pincode'] ?? $request->input('pincode') ?? $request->input('pin') ?? ''));
            $cleanPin = preg_replace('/[^0-9]/', '', explode('.', $pinVal)[0]);
            if ($cleanPin === '' && ! empty($core['address'] ?? $meta['address'] ?? $request->input('address'))) {
                $addr = (string) ($core['address'] ?? $meta['address'] ?? $request->input('address'));
                if (preg_match('/\b(7\d{5}|[1-9]\d{5})\b/', $addr, $m)) {
                    $cleanPin = $m[1];
                }
            }

            if ($cleanPin !== '') {
                $meta['pincode'] = $cleanPin;
                $matchedArea = Pincode::where('pincode', $cleanPin)->whereNotNull('area')->where('area', '!=', '')->value('area');

                if (! $matchedArea && strlen($cleanPin) === 6) {
                    try {
                        $res = Http::timeout(2)->get("https://api.postalpincode.in/pincode/{$cleanPin}");
                        if ($res->successful()) {
                            $data = $res->json();
                            $offices = $data[0]['PostOffice'] ?? [];
                            if (! empty($offices[0]['Name'])) {
                                $matchedArea = $offices[0]['Name'];
                                Pincode::firstOrCreate(
                                    ['pincode' => $cleanPin],
                                    [
                                        'area' => $matchedArea,
                                        'city' => $offices[0]['District'] ?? null,
                                        'status' => 'Serviceable',
                                        'created_by' => $request->user()->id,
                                    ]
                                );
                            }
                        }
                    } catch (\Throwable $e) {}
                }

                $curArea = trim((string) ($meta['area'] ?? $core['area'] ?? ''));
                if ($matchedArea && ($curArea === '' || empty($meta['area']))) {
                    $meta['area'] = $matchedArea;
                }
            }
        }

        $core = $this->applyAssignment($request, $core);
        $core['pipeline'] = $pipeline;
        $core['status'] = $core['status'] ?? 'new';

        $customer = Customer::create([...$core, 'meta' => $meta ?: null]);

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => 'system',
            'title' => 'Customer created',
            'body' => match ($core['pipeline']) {
                'operations' => 'Record added to Operations.',
                'call_crm' => 'Record added to CALL CRM.',
                default => 'Record added to CRM.',
            },
        ]);

        return back()->with('success', 'Customer created.');
    }

    public function show(Request $request, Customer $customer): JsonResponse
    {
        $this->authorizeMapped($request, $customer);
        $customer->load([
            'assignee',
            'activities.user',
            'operationCopy',
            'sourceCustomer',
            'products',
        ]);
        $formFields = $this->formFieldsFor($request, $customer->pipeline ?? 'crm');
        $noteTemplates = NoteTemplate::active()->forPipeline($customer->pipeline ?? 'crm')->ordered()->get(['id', 'title', 'body', 'status']);
        $statusField = CrmField::inPipeline($customer->pipeline ?? 'crm')->where('key', 'status')->first();
        $statusOptions = ! empty($statusField?->options)
            ? $statusField->options
            : ['new', 'interested', 'contacted', 'converted', 'lost', 'request'];

        $pincodeDirectory = $this->getPincodeDirectory();

        return response()->json([
            'customer' => $customer,
            'pincode_directory' => $pincodeDirectory,
            'html' => view('customers.partials.panel', compact(
                'customer',
                'formFields',
                'statusOptions',
                'noteTemplates',
                'pincodeDirectory'
            ))->render(),
        ]);
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($request->user()->canEditCustomers(), 403);
        $this->authorizeMapped($request, $customer);
        $fields = $this->formFieldsFor($request, $customer->pipeline ?? 'crm');
        $request->validate($this->fields->validationRules($fields));
        [$core, $meta] = $this->fields->splitPayload($request, $fields);

        if ($customer->isCallCrm() || ($core['pipeline'] ?? null) === 'call_crm') {
            $phone = trim((string) ($core['phone'] ?? data_get($meta, 'phone') ?? data_get($meta, 'phone_no') ?? data_get($meta, 'mobile') ?? ''));
            if ($phone !== '' && Customer::phoneExistsInPipeline($phone, 'call_crm', $customer->id)) {
                return back()
                    ->withInput()
                    ->withErrors(['phone' => "Customer with phone number {$phone} already exists in CALL CRM."]);
            }

            // Auto-fill area according to PIN (from Pincode Manager or Postal API)
            $pinVal = trim((string) ($meta['pincode'] ?? $core['pincode'] ?? $request->input('pincode') ?? $request->input('pin') ?? ''));
            $cleanPin = preg_replace('/[^0-9]/', '', explode('.', $pinVal)[0]);
            if ($cleanPin === '' && ! empty($core['address'] ?? $meta['address'] ?? $request->input('address'))) {
                $addr = (string) ($core['address'] ?? $meta['address'] ?? $request->input('address'));
                if (preg_match('/\b(7\d{5}|[1-9]\d{5})\b/', $addr, $m)) {
                    $cleanPin = $m[1];
                }
            }

            if ($cleanPin !== '') {
                $meta['pincode'] = $cleanPin;
                $matchedArea = Pincode::where('pincode', $cleanPin)->whereNotNull('area')->where('area', '!=', '')->value('area');

                if (! $matchedArea && strlen($cleanPin) === 6) {
                    try {
                        $res = Http::timeout(2)->get("https://api.postalpincode.in/pincode/{$cleanPin}");
                        if ($res->successful()) {
                            $data = $res->json();
                            $offices = $data[0]['PostOffice'] ?? [];
                            if (! empty($offices[0]['Name'])) {
                                $matchedArea = $offices[0]['Name'];
                                Pincode::firstOrCreate(
                                    ['pincode' => $cleanPin],
                                    [
                                        'area' => $matchedArea,
                                        'city' => $offices[0]['District'] ?? null,
                                        'status' => 'Serviceable',
                                        'created_by' => $request->user()->id,
                                    ]
                                );
                            }
                        }
                    } catch (\Throwable $e) {}
                }

                $curArea = trim((string) ($meta['area'] ?? $core['area'] ?? ''));
                if ($matchedArea && ($curArea === '' || empty($meta['area']))) {
                    $meta['area'] = $matchedArea;
                }
            }
        }

        $core = $this->applyAssignment($request, $core, $customer);

        if ($request->has('product_ids') || $request->has('products')) {
            $inputProdIds = $request->input('product_ids', $request->input('products', []));
            $inputProdIds = is_array($inputProdIds) ? array_values(array_filter(array_map('intval', $inputProdIds))) : [];
            $customer->products()->sync($inputProdIds);

            $selectedProds = \App\Models\Product::whereIn('id', $inputProdIds)->get(['id', 'name', 'code', 'price']);
            $meta['products'] = $selectedProds->toArray();
            $meta['product_ids'] = $inputProdIds;
        }

        $oldStatus = $customer->status;
        $customer->update([...$core, 'meta' => array_merge($customer->meta ?? [], $meta)]);

        if ($oldStatus !== $customer->status) {
            CustomerActivity::create([
                'customer_id' => $customer->id,
                'user_id' => $request->user()->id,
                'type' => 'status',
                'title' => 'Status updated',
                'body' => "{$oldStatus} → {$customer->status}",
            ]);
        }

        return back()->with('success', 'Customer updated.');
    }

    public function addActivity(Request $request, Customer $customer): RedirectResponse|JsonResponse
    {
        $this->authorizeMapped($request, $customer);
        $statusField = CrmField::inPipeline($customer->pipeline ?? 'crm')->where('key', 'status')->first();
        $statusOptions = ! empty($statusField?->options)
            ? $statusField->options
            : ['new', 'interested', 'contacted', 'converted', 'lost', 'request'];

        $data = $request->validate([
            'type' => ['required', 'in:note,feedback,status,call,whatsapp,email,sms'],
            'status_change' => ['nullable', 'string', 'max:100'],
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['nullable', 'string'],
            'mrp' => ['nullable'],
            'screenshot' => ['nullable', 'image', 'max:10240'],
            'follow_up' => ['nullable', 'boolean'],
            'follow_up_date' => ['nullable', 'date'],
            'follow_up_time_on' => ['nullable', 'boolean'],
            'follow_up_time' => ['nullable', 'date_format:H:i'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['nullable', 'image', 'max:10240'],
        ]);

        $activityType = $data['type'] === 'feedback' ? 'status' : $data['type'];
        $title = trim((string) ($data['title'] ?? ''));
        $body = trim((string) ($data['body'] ?? ''));

        $uploadedImages = [];
        $filesToUpload = [];
        if ($request->hasFile('images')) {
            $filesToUpload = array_merge($filesToUpload, (array) $request->file('images'));
        }
        if ($request->hasFile('screenshot')) {
            $filesToUpload[] = $request->file('screenshot');
        }
        if (! empty($filesToUpload)) {
            $uploadDir = public_path('uploads/activities/'.$customer->id);
            if (! is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            foreach ($filesToUpload as $imgFile) {
                if (! $imgFile || ! $imgFile->isValid()) {
                    continue;
                }
                $origName = $imgFile->getClientOriginalName();
                $ext = strtolower($imgFile->getClientOriginalExtension() ?: 'jpg');
                $safeName = uniqid('img_', true).'.'.$ext;
                $imgFile->move($uploadDir, $safeName);
                $relPath = 'uploads/activities/'.$customer->id.'/'.$safeName;
                $uploadedImages[] = [
                    'name' => $origName,
                    'path' => $relPath,
                    'url' => asset($relPath),
                ];
            }
        }

        $statusChangeVal = trim((string) ($data['status_change'] ?? ''));
        $targetStatus = null;
        if ($statusChangeVal !== '') {
            $lowerVal = strtolower($statusChangeVal);
            if (($customer->isOperations() || $customer->isBooking()) && in_array($lowerVal, ['success', 'wash success', 'completed'], true)) {
                $targetStatus = 'Success';
            } elseif (($customer->isOperations() || $customer->isBooking()) && in_array($lowerVal, ['cancel', 'cancelled', 'canceled'], true)) {
                $targetStatus = 'Cancelled';
            } elseif (($customer->isOperations() || $customer->isBooking()) && in_array($lowerVal, ['rescheduled', 'reschedule'], true)) {
                $targetStatus = 'Rescheduled';
            } elseif (($customer->isOperations() || $customer->isBooking()) && $lowerVal === 'pending') {
                $targetStatus = 'Pending';
            } else {
                $matched = collect($statusOptions)->first(fn ($s) => strtolower(trim((string)$s)) === $lowerVal);
                $targetStatus = $matched ?: $statusChangeVal;
            }
        }

        $isWashAction = $request->boolean('wash_action');
        $statusChanged = ($targetStatus !== null && strtolower((string)$targetStatus) !== strtolower((string)$customer->status))
            || ($isWashAction && $targetStatus !== null);
        $oldStatus = $customer->status;

        $followUp = $request->boolean('follow_up');
        $hasTime = $request->boolean('follow_up_time_on');
        $followDate = $data['follow_up_date'] ?? null;
        $followTime = $data['follow_up_time'] ?? null;

        if ($statusChanged && in_array(strtolower((string) $targetStatus), ['confirmed', 'confirm', 'converted', 'success'], true)) {
            $followUp = false;
            $hasTime = false;
            $followDate = null;
            $followTime = null;
        }

        if ($followUp && empty($followDate)) {
            return response()->json(['ok' => false, 'message' => 'Follow-up date required when Follow up is checked.'], 422);
        }
        if ($followUp && $hasTime && empty($followTime)) {
            return response()->json(['ok' => false, 'message' => 'Select a follow-up time, or uncheck Time.'], 422);
        }

        $updateFields = CrmField::inPipeline($customer->pipeline ?? 'crm')
            ->active()
            ->where('key', '!=', 'status')
            ->ordered()
            ->get()
            ->filter(fn ($f) => (bool) ($f->in_update ?? false))
            ->values();

        if ($customer->isOperations() && $updateFields->isEmpty()) {
            $crmUpdateKeys = CrmField::inPipeline('crm')
                ->active()
                ->where('key', '!=', 'status')
                ->get()
                ->filter(fn ($f) => (bool) ($f->in_update ?? false))
                ->pluck('key')
                ->all();

            $opAll = CrmField::inPipeline('operations')
                ->active()
                ->where('key', '!=', 'status')
                ->ordered()
                ->get();

            $updateFields = $opAll->filter(fn ($f) => in_array($f->maps_from, $crmUpdateKeys, true) || in_array($f->key, $crmUpdateKeys, true))->values();

            if ($updateFields->isEmpty()) {
                $skipKeys = ['name', 'email', 'phone', 'company', 'status', 'assigned_to', 'notes', 'date', 'entry_date', 'created_date', 'created_at'];
                $updateFields = $opAll->reject(fn ($f) => in_array(strtolower($f->key), $skipKeys, true))->values();
            }
        }

        $fieldChanges = [];
        $currentMeta = is_array($customer->meta) ? $customer->meta : [];
        $coreFieldUpdates = [];
        $inputUpdateFields = $request->input('update_fields', []);

        if (is_array($inputUpdateFields)) {
            foreach ($updateFields as $uf) {
                if (! array_key_exists($uf->key, $inputUpdateFields)) {
                    continue;
                }
                $newVal = trim((string) ($inputUpdateFields[$uf->key] ?? ''));
                $oldVal = trim((string) ($customer->fieldValue($uf->key) ?? ''));

                if ($newVal !== $oldVal) {
                    $fieldChanges[$uf->label] = [
                        'key' => $uf->key,
                        'from' => $oldVal !== '' ? $oldVal : '—',
                        'to' => $newVal !== '' ? $newVal : '—',
                    ];

                    if ($uf->isCore()) {
                        $coreFieldUpdates[$uf->key] = $newVal !== '' ? $newVal : null;
                    } else {
                        if ($newVal === '') {
                            unset($currentMeta[$uf->key]);
                        } else {
                            $currentMeta[$uf->key] = $newVal;
                        }
                    }

                    if (($uf->type === 'phone' || in_array($uf->key, ['phone', 'phone_no', 'mobile', 'contact', 'contact_no'], true)) && $newVal !== '') {
                        $coreFieldUpdates['phone'] = $newVal;
                    }
                    if (($uf->type === 'email' || in_array($uf->key, ['email', 'email_address', 'mail'], true)) && $newVal !== '') {
                        $coreFieldUpdates['email'] = $newVal;
                    }
                }
            }
        }

        $selectedProductNames = [];
        $inputProdIds = [];
        if ($request->has('product_ids') || $request->has('products')) {
            $rawInput = $request->input('product_ids', $request->input('products', []));
            $inputProdIds = is_array($rawInput) ? array_values(array_filter(array_map('intval', $rawInput))) : [];
            if (! empty($inputProdIds)) {
                $customer->products()->syncWithoutDetaching($inputProdIds);
                $existingMetaIds = (array) ($currentMeta['product_ids'] ?? []);
                $allProdIds = array_values(array_unique(array_merge(array_map('intval', $existingMetaIds), $inputProdIds)));
                $currentMeta['product_ids'] = $allProdIds;
                $selectedProds = \App\Models\Product::whereIn('id', $allProdIds)->get(['id', 'name', 'code', 'price']);
                $currentMeta['products'] = $selectedProds->toArray();
                $selectedProductNames = \App\Models\Product::whereIn('id', $inputProdIds)->pluck('name')->all();
            }
        }

        $isCallCrm = $customer->isCallCrm();
        $isAssignServiceRequested = $request->boolean('assign_service') || $request->boolean('assign_to_booking');

        // Requirement: in Call CRM, at least 1 product must be selected before posting update
        if ($isCallCrm && empty($inputProdIds)) {
            $msg = 'Please select at least 1 product.';
            return $request->wantsJson()
                ? response()->json(['ok' => false, 'code' => 'min_product', 'message' => $msg], 422)
                : back()->withErrors(['product_ids' => $msg]);
        }

        if ($body === '' || strtolower($body) === 'null') {
            if ($statusChanged && $followUp) {
                $body = "Status updated to {$targetStatus} and follow-up scheduled.";
            } elseif ($statusChanged) {
                $body = "Status updated to {$targetStatus}.";
            } elseif ($followUp) {
                $body = "Follow-up scheduled.";
            } elseif (! empty($fieldChanges)) {
                $parts = [];
                foreach ($fieldChanges as $label => $chg) {
                    $parts[] = "{$label}: {$chg['from']} → {$chg['to']}";
                }
                $body = "Updated " . implode(', ', $parts) . ".";
            } elseif (! empty($selectedProductNames)) {
                $body = "Products selected: " . implode(', ', $selectedProductNames) . ".";
            } elseif (! empty($uploadedImages)) {
                $body = "Uploaded " . count($uploadedImages) . " image(s).";
            } else {
                return response()->json(['ok' => false, 'message' => 'Please write feedback/note, select products, upload an image, change status/fields, or set a follow-up.'], 422);
            }
        }

        $followUpAt = null;
        $followUpHasTime = false;
        if ($followUp) {
            $followUpAt = $hasTime
                ? $followDate.' '.$followTime.':00'
                : $followDate.' 00:00:00';
            $followUpHasTime = $hasTime;
            unset($currentMeta['booking_slot_time']);
        } elseif ($statusChanged && in_array(strtolower((string) $targetStatus), ['confirmed', 'confirm', 'converted'], true)) {
            $followUpAt = now();
            $followUpHasTime = false;
        } elseif (! $customer->follow_up && $customer->follow_up_at) {
            // Preserve existing booking confirmation date if user just posts a note without follow-up
            $followUpAt = $customer->follow_up_at;
            $followUpHasTime = (bool) $customer->follow_up_has_time;
        }

        if ($request->filled('mrp')) {
            $rawMrp = preg_replace('/[^0-9.]/', '', (string) $request->input('mrp'));
            if ($rawMrp !== '') {
                $currentMeta['mrp'] = round((float) $rawMrp, 2);
            }
        }

        $customerData = array_merge($coreFieldUpdates, [
            'last_contact_at' => now(),
            'follow_up' => $followUp,
            'follow_up_at' => $followUpAt,
            'follow_up_has_time' => $followUpHasTime,
            'meta' => $currentMeta ?: null,
        ]);

        if ($isCallCrm && $isAssignServiceRequested) {
            $currentMeta['label'] = 'Engaged';
            $customerData['meta'] = $currentMeta;
        }

        if ($statusChanged) {
            $customerData['status'] = $targetStatus;
            if ($title === '') {
                $title = 'Update · '.$oldStatus.' → '.$targetStatus;
            }
        } elseif ($title === '') {
            $title = ucfirst($activityType).' update';
        }

        $customer->update($customerData);

        $meta = [];
        if ($statusChanged) {
            $meta['status_from'] = $oldStatus;
            $meta['status_to'] = $targetStatus;
        }
        if ($followUp) {
            $meta['follow_up'] = true;
            $meta['follow_up_at'] = $followUpAt;
            $meta['follow_up_has_time'] = $hasTime;
        }
        if (! empty($fieldChanges)) {
            $meta['field_changes'] = $fieldChanges;
        }
        if (! empty($uploadedImages)) {
            $meta['images'] = $uploadedImages;
        }
        if (! empty($selectedProductNames)) {
            $meta['products'] = $selectedProductNames;
        }

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => $activityType,
            'title' => $title,
            'body' => $body,
            'meta' => $meta ?: null,
        ]);

        // If this is a TEAM OPS record, sync status & mapped field updates to CRM customer and Booking Slot
        if ($customer->isOperations()) {
            $sourceCustomer = $customer->source_customer_id
                ? Customer::find($customer->source_customer_id)
                : Customer::query()
                    ->where('pipeline', 'crm')
                    ->whereRaw('LOWER(name) = ?', [strtolower(trim((string) $customer->name))])
                    ->latest('id')
                    ->first();

            if ($sourceCustomer) {
                $srcCore = [];
                if ($statusChanged && $targetStatus !== null) {
                    $srcCore['status'] = $targetStatus;
                    $srcCore['last_contact_at'] = now();
                }

                if (is_array($inputUpdateFields) && $updateFields->isNotEmpty()) {
                    $srcMeta = is_array($sourceCustomer->meta) ? $sourceCustomer->meta : [];
                    foreach ($updateFields as $uf) {
                        $mappedCrmKey = trim((string) ($uf->maps_from ?? ''));
                        if ($mappedCrmKey === '' || ! array_key_exists($uf->key, $inputUpdateFields)) {
                            continue;
                        }
                        $val = trim((string) ($inputUpdateFields[$uf->key] ?? ''));
                        if (in_array($mappedCrmKey, CrmField::CORE_KEYS, true)) {
                            $srcCore[$mappedCrmKey] = $val !== '' ? $val : null;
                        } else {
                            if ($val === '') {
                                unset($srcMeta[$mappedCrmKey]);
                            } else {
                                $srcMeta[$mappedCrmKey] = $val;
                            }
                        }
                    }
                    if ($srcMeta !== (is_array($sourceCustomer->meta) ? $sourceCustomer->meta : [])) {
                        $srcCore['meta'] = $srcMeta ?: null;
                    }
                }

                if (! empty($srcCore)) {
                    $sourceCustomer->update($srcCore);
                }

                CustomerActivity::create([
                    'customer_id' => $sourceCustomer->id,
                    'user_id' => $request->user()->id,
                    'type' => $activityType,
                    'title' => 'OPS · '.$title,
                    'body' => $body,
                    'meta' => $meta ?: null,
                ]);
            }

            if ($statusChanged && $targetStatus !== null) {
                $lowerTarget = strtolower((string) $targetStatus);
                $isCancelledTarget = in_array($lowerTarget, ['cancel', 'cancelled', 'canceled', 'lost'], true);
                $newSlotStatus = match (true) {
                    in_array($lowerTarget, ['success', 'wash success', 'completed', 'converted'], true) => \App\Models\BookingSlot::STATUS_SUCCESS,
                    $isCancelledTarget => \App\Models\BookingSlot::STATUS_AVAILABLE,
                    default => \App\Models\BookingSlot::STATUS_BOOKED,
                };

                $slotMetaId = (int) data_get($customer->meta, 'booking_slot_id', 0);
                if ($slotMetaId > 0) {
                    $slotsToUpdate = \App\Models\BookingSlot::where('id', $slotMetaId)->get();
                } else {
                    $targetIds = array_values(array_filter([
                        $customer->id,
                        $customer->source_customer_id,
                        $sourceCustomer?->id,
                    ]));

                    $slotQuery = \App\Models\BookingSlot::query()->where(function ($q) use ($targetIds, $customer) {
                        if (! empty($targetIds)) {
                            $q->whereIn('customer_id', $targetIds);
                        }
                        if (trim((string) $customer->name) !== '') {
                            $q->orWhereRaw('LOWER(customer_name) = ?', [strtolower(trim((string) $customer->name))]);
                        }
                    });

                    $slotsToUpdate = collect();
                    if ($customer->follow_up_at) {
                        $slotsToUpdate = (clone $slotQuery)
                            ->whereDate('slot_date', $customer->follow_up_at->toDateString())
                            ->get();
                    }
                    if ($slotsToUpdate->isEmpty()) {
                        $slotsToUpdate = $slotQuery->latest('slot_date')->limit(1)->get();
                    }
                }

                foreach ($slotsToUpdate as $bSlot) {
                    if ($isCancelledTarget) {
                        $bSlot->update([
                            'status' => \App\Models\BookingSlot::STATUS_AVAILABLE,
                            'customer_id' => null,
                            'customer_name' => null,
                            'customer_phone' => null,
                            'car_model' => null,
                            'service_type' => null,
                            'mrp' => null,
                            'selling_price' => null,
                            'price' => null,
                            'booked_by' => null,
                            'booked_at' => null,
                        ]);
                    } else {
                        $bSlot->update(['status' => $newSlotStatus]);
                    }
                }
            }
        }

        // If this is an ASSIGN SERVICE (booking) record, synchronize with main Call CRM lead
        if ($customer->isBooking() && $customer->source_customer_id) {
            $mainCallCrmCustomer = Customer::find($customer->source_customer_id);
            if ($mainCallCrmCustomer && $mainCallCrmCustomer->isCallCrm()) {
                $lowerTarget = strtolower(trim((string) $targetStatus));
                if (in_array($lowerTarget, ['success', 'completed', 'done', 'converted'], true)) {
                    // Success -> Call CRM status becomes 'Existing' AND label reset to 'Open'
                    $mainMeta = is_array($mainCallCrmCustomer->meta) ? $mainCallCrmCustomer->meta : [];
                    $mainMeta['label'] = 'Open';
                    $mainCallCrmCustomer->update([
                        'status' => 'Existing',
                        'meta' => $mainMeta,
                        'last_contact_at' => now(),
                    ]);
                    CustomerActivity::create([
                        'customer_id' => $mainCallCrmCustomer->id,
                        'user_id' => $request->user()->id,
                        'type' => 'status',
                        'title' => 'Service Completed · Status → Existing (Label → Open)',
                        'body' => 'Service #' . $customer->id . ' completed successfully. Call CRM status updated to Existing and Label reset to Open.',
                        'meta' => [
                            'status_from' => $mainCallCrmCustomer->status,
                            'status_to' => 'Existing',
                            'label' => 'Open',
                            'service_id' => $customer->id,
                        ],
                    ]);
                } elseif (in_array($lowerTarget, ['cancelled', 'cancel', 'lost'], true)) {
                    // Cancelled -> Call CRM status reverts to 'Pending' AND label reset to 'Open'
                    $mainMeta = is_array($mainCallCrmCustomer->meta) ? $mainCallCrmCustomer->meta : [];
                    $mainMeta['label'] = 'Open';
                    $mainCallCrmCustomer->update([
                        'status' => 'Pending',
                        'meta' => $mainMeta,
                        'last_contact_at' => now(),
                    ]);
                    CustomerActivity::create([
                        'customer_id' => $mainCallCrmCustomer->id,
                        'user_id' => $request->user()->id,
                        'type' => 'status',
                        'title' => 'Service Cancelled · Status → Pending (Label → Open)',
                        'body' => 'Service #' . $customer->id . ' was cancelled. Reason: ' . ($body ?: 'No reason provided') . '. Call CRM status reverted to Pending and Label reset to Open.',
                        'meta' => [
                            'status_from' => $mainCallCrmCustomer->status,
                            'status_to' => 'Pending',
                            'label' => 'Open',
                            'service_id' => $customer->id,
                        ],
                    ]);
                }
                // Reschedule / Follow Up: Call CRM status is kept unchanged!
            }
        }

        // If this is a CALL CRM record and user clicked Assign Service OR status changed to 'Engaged'/'Booked', assign a new DB row in Booking
        if ($customer->isCallCrm() && ($isAssignServiceRequested || ($statusChanged && in_array(strtolower(trim((string) $targetStatus)), ['engaged', 'booked', 'booking'], true)))) {
            $pidsForCopy = ! empty($inputProdIds)
                ? $inputProdIds
                : $customer->products()->pluck('products.id')->map(fn ($id) => (int) $id)->all();

            $selectedProducts = \App\Models\Product::whereIn('id', $pidsForCopy)->get();
            $productNamesList = $selectedProducts->map(fn ($p) => $p->name . ($p->code ? " (#{$p->code})" : ''))->all();
            $productNamesStr = implode(', ', $productNamesList);

            // Determine follow up date for the booking
            $bookingFollowUpDate = $followUpAt
                ? \Carbon\Carbon::parse($followUpAt)->startOfDay()
                : now()->startOfDay();

            $mrpInput = $request->input('mrp');
            $mrpVal = ($mrpInput !== null && $mrpInput !== '') ? round((float) $mrpInput, 2) : null;
            if ($mrpVal === null) {
                $existingCustomerMrp = $customer->fieldValue('mrp') ?? $customer->fieldValue('mrp_price');
                if ($existingCustomerMrp !== null && $existingCustomerMrp !== '') {
                    $cleanVal = preg_replace('/[^0-9.]/', '', (string) $existingCustomerMrp);
                    if ($cleanVal !== '') {
                        $mrpVal = round((float) $cleanVal, 2);
                    }
                }
            }

            $attrs = $customer->mappedBookingAttributes();
            $copyMeta = $attrs['meta'] ?? [];
            $copyMeta['product_ids'] = $pidsForCopy;
            if ($mrpVal !== null) {
                $copyMeta['mrp'] = $mrpVal;
            }
            $attrs['meta'] = $copyMeta;
            $attrs['follow_up'] = true;
            $attrs['follow_up_at'] = $bookingFollowUpDate;
            $attrs['follow_up_has_time'] = (bool) $hasTime;
            $attrs['status'] = 'New';
            $attrs['source_customer_id'] = $customer->id;

            $copy = Customer::create($attrs);
            if (! empty($pidsForCopy)) {
                $copy->products()->sync($pidsForCopy);
            }

            if ($mrpVal !== null) {
                $cMeta = is_array($customer->meta) ? $customer->meta : [];
                $cMeta['mrp'] = $mrpVal;
                $customer->update(['meta' => $cMeta]);
            }

            $metaProductsPayload = $selectedProducts->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $p->code,
                'price' => (float) $p->price,
            ])->values()->all();

            $mrpText = $mrpVal !== null ? " · MRP: ₹" . number_format($mrpVal, 2) : "";

            CustomerActivity::create([
                'customer_id' => $customer->id,
                'user_id' => $request->user()->id,
                'type' => 'status',
                'title' => 'Assigned to Service',
                'body' => "Assigned to Service (#{$copy->id}) with product(s): {$productNamesStr}{$mrpText}." . ($statusChanged ? " Status: {$targetStatus}." : ''),
                'meta' => [
                    'products' => $metaProductsPayload,
                    'mrp' => $mrpVal,
                ],
            ]);

            CustomerActivity::create([
                'customer_id' => $copy->id,
                'user_id' => $request->user()->id,
                'type' => 'system',
                'title' => 'Received from Call CRM',
                'body' => "Assigned from Call CRM #{$customer->id} with product(s): {$productNamesStr}{$mrpText}.",
                'meta' => [
                    'products' => $metaProductsPayload,
                    'mrp' => $mrpVal,
                ],
            ]);
        }

        if ($request->wantsJson()) {
            $customer->load(['assignee', 'activities.user', 'products']);
            $formFields = $this->formFieldsFor($request, $customer->pipeline ?? 'crm');
            $customer->refresh();
            $customer->load(['assignee', 'activities.user', 'products']);

            $followUpHtml = $customer->actionDateCellHtml();
            $allActiveProducts = \App\Models\Product::active()->ordered()->get();
            $productsHtml = $customer->productBadgesHtml($allActiveProducts, false);
            $productsListHtml = $customer->productBadgesHtml($allActiveProducts, true);

            // Recompute product cards counts for header
            $pipeline = $customer->pipeline ?? 'call_crm';
            $countQuery = $this->mappedCustomers($request)->inPipeline($pipeline);
            $allLeadsCount = (clone $countQuery)->count();
            $updatedProductCards = [];
            foreach ($allActiveProducts as $prod) {
                $checkedCount = (clone $countQuery)->where(function ($sub) use ($prod) {
                    $sub->whereHas('products', fn ($p) => $p->where('products.id', $prod->id))
                        ->orWhereJsonContains('meta->product_ids', (int) $prod->id)
                        ->orWhereJsonContains('meta->product_ids', (string) $prod->id);
                })->count();
                $updatedProductCards[] = [
                    'id' => $prod->id,
                    'pending_count' => max(0, $allLeadsCount - $checkedCount),
                    'checked_count' => $checkedCount,
                    'total_count' => $allLeadsCount,
                ];
            }

            $toneMap = [
                'new' => 'text-sky-700 bg-sky-50',
                'pending' => 'text-amber-800 bg-amber-100',
                'engaged' => 'text-purple-700 bg-purple-100',
                'booked' => 'text-purple-700 bg-purple-100',
                'no answer' => 'text-slate-700 bg-slate-100',
                'follow-up' => 'text-amber-800 bg-amber-100',
                'interested' => 'text-teal-700 bg-teal-50',
                'contacted' => 'text-blue-700 bg-blue-50',
                'converted' => 'text-emerald-700 bg-emerald-50',
                'success' => 'text-emerald-700 bg-emerald-50',
                'cancelled' => 'text-rose-700 bg-rose-50',
                'lost' => 'text-rose-700 bg-rose-50',
                'confirmed' => 'text-emerald-700 bg-emerald-50',
                'request' => 'text-amber-800 bg-amber-50',
            ];
            $statusToneClass = $toneMap[strtolower((string)$customer->status)] ?? 'bg-sky-50 text-sky-800';

            return response()->json([
                'ok' => true,
                'customer_id' => $customer->id,
                'status' => $customer->status,
                'status_tone_class' => $statusToneClass,
                'follow_up' => (bool) $customer->follow_up,
                'follow_up_at' => $customer->follow_up_at?->toIso8601String(),
                'follow_up_label' => ($customer->follow_up && $customer->follow_up_at)
                    ? 'FU '.$customer->follow_up_at->format('d M')
                    : null,
                'follow_up_html' => $followUpHtml,
                'list_date_html' => $customer->listDateSummaryHtml(),
                'products_html' => $productsHtml,
                'products_list_html' => $productsListHtml,
                'product_cards' => $updatedProductCards,
                'html' => view('customers.partials.panel', [
                    'customer' => $customer,
                    'formFields' => $formFields,
                    'statusOptions' => $statusOptions,
                    'noteTemplates' => NoteTemplate::active()->forPipeline($customer->pipeline ?? 'crm')->ordered()->get(['id', 'title', 'body', 'status']),
                    'pincodeDirectory' => $this->getPincodeDirectory(),
                ])->render(),
            ]);
        }

        return back()->with('success', 'Activity added.');
    }

    public function autoAction(Request $request, Customer $customer, string $channel): JsonResponse
    {
        $this->authorizeMapped($request, $customer);
        $channel = strtolower($channel);
        abort_unless($channel === 'call', 404);

        $phone = preg_replace('/\D+/', '', (string) $customer->phone);
        if ($phone === '') {
            return response()->json(['ok' => false, 'message' => 'Phone number missing.'], 422);
        }

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => 'call',
            'title' => 'Call',
            'body' => "Call initiated to {$customer->phone}.",
        ]);

        $customer->update(['last_contact_at' => now()]);
        $customer->load(['assignee', 'activities.user']);
        $formFields = $this->formFieldsFor($request, $customer->pipeline ?? 'crm');

        return response()->json([
            'ok' => true,
            'open_url' => 'tel:'.$phone,
            'html' => view('customers.partials.panel', [
                'customer' => $customer,
                'formFields' => $formFields,
                'noteTemplates' => NoteTemplate::active()->forPipeline($customer->pipeline ?? 'crm')->ordered()->get(['id', 'title', 'body', 'status']),
            ])->render(),
        ]);
    }

    public function compose(Request $request, Customer $customer): JsonResponse
    {
        $this->authorizeMapped($request, $customer);
        if ($request->input('link') === '') {
            $request->merge(['link' => null]);
        }

        $data = $request->validate([
            'channel' => ['required', 'in:whatsapp,email,sms'],
            'message' => ['required', 'string'],
            'subject' => ['nullable', 'string', 'max:200'],
            'link' => ['nullable', 'url', 'max:500'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => ['file', 'max:10240', 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,txt,zip'],
        ]);

        $channel = $data['channel'];
        $phone = preg_replace('/\D+/', '', (string) $customer->phone);
        $email = trim((string) $customer->email);

        if (in_array($channel, ['whatsapp', 'sms'], true) && $phone === '') {
            return response()->json(['ok' => false, 'message' => 'Phone number missing.'], 422);
        }
        if ($channel === 'email' && $email === '') {
            return response()->json(['ok' => false, 'message' => 'Email missing.'], 422);
        }

        $message = trim($data['message']);
        $link = trim((string) ($data['link'] ?? ''));
        $attachments = [];

        if ($request->hasFile('files')) {
            foreach ($request->file('files') as $file) {
                $path = $file->store('compose/'.$customer->id, 'public');
                $url = asset('storage/'.$path);
                $attachments[] = [
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'url' => $url,
                    'mime' => $file->getClientMimeType(),
                    'size' => $file->getSize(),
                ];
            }
        }

        $parts = [$message];
        if ($link !== '') {
            $parts[] = $link;
        }
        foreach ($attachments as $a) {
            $parts[] = $a['url'];
        }
        $fullText = implode("\n\n", $parts);

        $titles = ['whatsapp' => 'WhatsApp', 'email' => 'Email', 'sms' => 'SMS'];
        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => $channel,
            'title' => $titles[$channel].(! empty($data['subject']) ? ' · '.$data['subject'] : ''),
            'body' => $fullText,
            'meta' => [
                'link' => $link ?: null,
                'attachments' => $attachments ?: null,
                'subject' => $data['subject'] ?? null,
            ],
        ]);

        $customer->update(['last_contact_at' => now()]);
        $customer->load(['assignee', 'activities.user']);
        $formFields = $this->formFieldsFor($request, $customer->pipeline ?? 'crm');

        $openUrl = match ($channel) {
            'whatsapp' => 'https://wa.me/'.$phone.'?text='.rawurlencode($fullText),
            'email' => 'mailto:'.rawurlencode($email)
                .'?subject='.rawurlencode($data['subject'] ?: 'Hello '.$customer->name)
                .'&body='.rawurlencode($fullText),
            'sms' => 'sms:'.$phone.'?body='.rawurlencode($fullText),
        };

        return response()->json([
            'ok' => true,
            'open_url' => $openUrl,
            'html' => view('customers.partials.panel', [
                'customer' => $customer,
                'formFields' => $formFields,
                'noteTemplates' => NoteTemplate::active()->forPipeline($customer->pipeline ?? 'crm')->ordered()->get(['id', 'title', 'body', 'status']),
            ])->render(),
        ]);
    }

    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($request->user()->canDeleteCustomers(), 403);
        $this->authorizeMapped($request, $customer);

        // Release / delete any BookingSlot linked to this customer or Team Ops record
        $slotMetaId = (int) data_get($customer->meta, 'booking_slot_id', 0);
        if ($slotMetaId > 0) {
            \App\Models\BookingSlot::where('id', $slotMetaId)->delete();
        }

        if ($customer->isOperations()) {
            $slotQuery = \App\Models\BookingSlot::query()->where(function ($q) use ($customer) {
                $ids = array_values(array_filter([$customer->id, $customer->source_customer_id]));
                if (! empty($ids)) {
                    $q->whereIn('customer_id', $ids);
                }
                if (trim((string) $customer->name) !== '') {
                    $q->orWhereRaw('LOWER(customer_name) = ?', [strtolower(trim((string) $customer->name))]);
                }
            });

            if ($customer->follow_up_at) {
                $deleted = (clone $slotQuery)
                    ->whereDate('slot_date', $customer->follow_up_at->toDateString())
                    ->delete();
                if ($deleted === 0) {
                    $slotQuery->latest('slot_date')->limit(1)->delete();
                }
            } else {
                $slotQuery->delete();
            }
        } else {
            \App\Models\BookingSlot::where('customer_id', $customer->id)->delete();
        }

        $customer->delete();

        return back()->with('success', 'Customer deleted.');
    }

    public function assignToOperations(Request $request, Customer $customer): JsonResponse|RedirectResponse
    {
        $this->authorizeMapped($request, $customer);

        abort_unless($request->user()->canAccessCrm(), 403);

        if ($customer->isOperations()) {
            return $request->wantsJson()
                ? response()->json(['ok' => false, 'message' => 'This record is already in Operations.'], 422)
                : back()->withErrors(['customer' => 'This record is already in Operations.']);
        }

        if (Customer::where('source_customer_id', $customer->id)->exists()) {
            return $request->wantsJson()
                ? response()->json(['ok' => false, 'message' => 'Already assigned to Operation Team.'], 422)
                : back()->withErrors(['customer' => 'Already assigned to Operation Team.']);
        }

        $copy = Customer::create($customer->mappedOperationAttributes());
        $copy->update(['status' => 'Pending']);

        $setting = OperationSetting::current();
        $oldStatus = $customer->status;
        $newStatus = $setting->status ?: $customer->status;
        $statusChanged = $newStatus !== $oldStatus;

        $customer->update([
            'status' => $newStatus,
            'follow_up' => false,
            'follow_up_at' => null,
            'follow_up_has_time' => false,
        ]);

        $title = trim((string) $setting->title) ?: 'Assigned to Operation Team';
        $body = trim((string) $setting->body) ?: 'Lead handed over to Operation Team.';
        $meta = [];
        if ($statusChanged) {
            $meta['status_from'] = $oldStatus;
            $meta['status_to'] = $newStatus;
        }
        $meta['follow_up_cleared'] = true;

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => $statusChanged ? 'status' : 'note',
            'title' => $title,
            'body' => $body,
            'meta' => $meta ?: null,
        ]);

        CustomerActivity::create([
            'customer_id' => $copy->id,
            'user_id' => $request->user()->id,
            'type' => 'system',
            'title' => 'Received from CRM',
            'body' => 'Copied from CRM #'.$customer->id.' using mapped Operation fields.',
        ]);

        $customer->refresh();

        if ($request->wantsJson()) {
            $customer->load(['assignee', 'activities.user', 'operationCopy']);
            $formFields = $this->formFieldsFor($request, $customer->pipeline ?? 'crm');

            return response()->json([
                'ok' => true,
                'message' => 'Assigned to Operation Team.',
                'customer_id' => $customer->id,
                'follow_up' => false,
                'follow_up_label' => null,
                'follow_up_html' => '<span class="text-slate-400">—</span>',
                'html' => view('customers.partials.panel', [
                    'customer' => $customer,
                    'formFields' => $formFields,
                    'noteTemplates' => NoteTemplate::active()->forPipeline($customer->pipeline ?? 'crm')->ordered()->get(['id', 'title', 'body', 'status']),
                ])->render(),
            ]);
        }

        return back()->with('success', 'Assigned to Operation Team.');
    }

    public function assignToBooking(Request $request, Customer $customer): JsonResponse|RedirectResponse
    {
        $this->authorizeMapped($request, $customer);

        abort_unless($request->user()->canAccessCallCrm() || $request->user()->canAccessBooking(), 403);

        if ($customer->isBooking()) {
            return $request->wantsJson()
                ? response()->json(['ok' => false, 'message' => 'This record is already in Assign Service.'], 422)
                : back()->withErrors(['customer' => 'This record is already in Assign Service.']);
        }

        $pids = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('product_ids', [])))));
        if (empty($pids)) {
            $msg = 'Please select minimum 1 product to Assign Service.';
            return $request->wantsJson()
                ? response()->json(['ok' => false, 'code' => 'min_product', 'message' => $msg], 422)
                : back()->withErrors(['product_ids' => $msg]);
        }

        $selectedProducts = \App\Models\Product::whereIn('id', $pids)->get();
        $productNamesList = $selectedProducts->map(fn ($p) => $p->name . ($p->code ? " (#{$p->code})" : ''))->all();
        $productNamesStr = implode(', ', $productNamesList);

        // Attach selected products to Call CRM customer without detaching previously checked products
        $customer->products()->syncWithoutDetaching($pids);
        $cMeta = $customer->meta ?? [];
        $existingCustomerMetaIds = array_map('intval', (array) ($cMeta['product_ids'] ?? []));
        $cMeta['product_ids'] = array_values(array_unique(array_merge($existingCustomerMetaIds, $pids)));

        $existingBookingCount = Customer::where('pipeline', 'booking')
            ->where('source_customer_id', $customer->id)
            ->count();

        $isFirstAssign = $existingBookingCount === 0;

        // Always create a NEW DB row in Assign Service (booking pipeline) for every assignment
        $followUpInput = trim((string) $request->input('follow_up_date', ''));
        try {
            $followUpDate = $followUpInput !== ''
                ? \Carbon\Carbon::parse($followUpInput)->startOfDay()
                : now()->startOfDay();
        } catch (\Throwable) {
            $followUpDate = now()->startOfDay();
        }

        $attrs = $customer->mappedBookingAttributes();
        $copyMeta = $attrs['meta'] ?? [];
        $copyMeta['product_ids'] = $pids;
        $attrs['meta'] = $copyMeta;
        $attrs['follow_up'] = true;
        $attrs['follow_up_at'] = $followUpDate;
        $attrs['follow_up_has_time'] = false;
        $copy = Customer::create($attrs);
        $copy->products()->sync($pids);

        $oldStatus = $customer->status;
        $cMeta['label'] = 'Engaged';
        $customer->update([
            // Keep customer's status unchanged, set label to Engaged
            'meta' => $cMeta,
            'last_contact_at' => now(),
        ]);

        $metaProductsPayload = $selectedProducts->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'code' => $p->code,
            'price' => (float) $p->price,
        ])->values()->all();

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'type' => 'system',
            'title' => $isFirstAssign ? 'Assigned to Service' : 'Multi-Assigned to Service',
            'body' => "Assigned to Service (#{$copy->id}) with product(s): {$productNamesStr}. Label set to Engaged.",
            'meta' => ['products' => $metaProductsPayload, 'label' => 'Engaged'],
        ]);

        CustomerActivity::create([
            'customer_id' => $copy->id,
            'user_id' => $request->user()->id,
            'type' => 'system',
            'title' => $isFirstAssign ? 'Received from Call CRM' : 'Additional Service Product Assigned',
            'body' => "Assigned from Call CRM #{$customer->id} with product(s): {$productNamesStr}.",
            'meta' => ['products' => $metaProductsPayload],
        ]);

        $customer->refresh();

        if ($request->wantsJson()) {
            $customer->load(['assignee', 'activities.user', 'bookingCopy', 'bookingCopies.products', 'products']);
            $formFields = $this->formFieldsFor($request, $customer->pipeline ?? 'call_crm');
            $allActiveProducts = \App\Models\Product::active()->ordered()->get();

            return response()->json([
                'ok' => true,
                'message' => 'Assigned to Service successfully with product(s): ' . $productNamesStr,
                'customer_id' => $customer->id,
                'booking_id' => $copy->id,
                'status' => $customer->status,
                'assigned_product_ids' => $customer->assignedBookingProductIds(),
                'product_badges_html' => $customer->productBadgesHtml($allActiveProducts, false),
                'product_badges_compact_html' => $customer->productBadgesHtml($allActiveProducts, true),
                'html' => view('customers.partials.panel', [
                    'customer' => $customer,
                    'formFields' => $formFields,
                    'noteTemplates' => NoteTemplate::active()->forPipeline($customer->pipeline ?? 'crm')->ordered()->get(['id', 'title', 'body', 'status']),
                    'pincodeDirectory' => $this->getPincodeDirectory(),
                ])->render(),
            ]);
        }

        return back()->with('success', 'Assigned to Service successfully.');
    }

    public function bulkMap(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canBulkMap(), 403);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:customers,id'],
            'assigned_to' => ['required', 'exists:users,id'],
        ]);

        $agent = User::findOrFail($data['assigned_to']);
        $ids = collect($data['ids'])->unique()->values();

        Customer::whereIn('id', $ids)->update(['assigned_to' => $agent->id]);

        foreach ($ids as $id) {
            CustomerActivity::create([
                'customer_id' => $id,
                'user_id' => $request->user()->id,
                'type' => 'system',
                'title' => 'User mapping updated',
                'body' => "Bulk mapped to {$agent->name}.",
            ]);
        }

        return back()->with('success', "Mapped {$ids->count()} customers to {$agent->name}.");
    }

    public function bulkWhatsapp(Request $request): JsonResponse
    {
        $setting = WhatsappSetting::current();
        $targetPhone = $setting->normalizedPhone();

        if (empty($targetPhone)) {
            return response()->json([
                'ok' => false,
                'message' => 'Please set the WhatsApp number in Settings first.',
                'settings_url' => route('settings.index', ['tab' => 'whatsapp']),
            ], 422);
        }

        $rawIds = $request->input('ids');
        if (is_string($rawIds)) {
            $rawIds = explode(',', $rawIds);
        }
        $ids = is_array($rawIds) ? array_filter(array_map('intval', $rawIds)) : [];

        if (empty($ids)) {
            return response()->json(['ok' => false, 'message' => 'Please select at least one customer.'], 422);
        }

        $customers = Customer::query()
            ->whereIn('id', $ids)
            ->visibleTo($request->user())
            ->with('assignee')
            ->orderBy('id', 'desc')
            ->get();

        if ($customers->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'No accessible customers found.'], 404);
        }

        $pipeline = $customers->first()->pipeline ?? 'crm';
        $crmFields = CrmField::inPipeline($pipeline)->active()->ordered()->get();

        $lines = [];
        $count = $customers->count();
        $lines[] = "📋 *CUSTOMER LEAD DATA* (" . $count . " " . ($count > 1 ? "Records" : "Record") . ")";
        $lines[] = "📅 *Date:* " . now()->format('d M Y, h:i A');
        $lines[] = "━━━━━━━━━━━━━━━━━━━━";

        foreach ($customers as $index => $customer) {
            $num = $count > 1 ? " #" . ($index + 1) : "";
            $lines[] = "👤 *CUSTOMER{$num}:* *" . trim($customer->name) . "*";

            foreach ($crmFields as $f) {
                if ($f->key === 'name') {
                    continue;
                }
                $val = $customer->fieldValue($f->key);
                if ($f->key === 'assigned_to') {
                    $val = $customer->assignee?->name;
                }
                if ($val !== null && $val !== '' && ! (is_array($val) && empty($val))) {
                    if (is_array($val)) {
                        $val = implode(', ', $val);
                    }
                    $lines[] = "• *{$f->label}:* " . trim((string) $val);
                }
            }

            if ($customer->follow_up && $customer->follow_up_at) {
                $lines[] = "• *Follow-up:* " . $customer->followUpScheduleLabel();
            }

            if ($index < $count - 1) {
                $lines[] = "────────────────────";
            }
        }

        $messageText = implode("\n", $lines);
        $encodedText = rawurlencode($messageText);
        $whatsappUrl = "https://api.whatsapp.com/send?phone={$targetPhone}&text={$encodedText}";

        return response()->json([
            'ok' => true,
            'phone' => $targetPhone,
            'url' => $whatsappUrl,
            'count' => $count,
        ]);
    }

    public function bulkEmail(Request $request): JsonResponse
    {
        $rawIds = $request->input('ids');
        if (is_string($rawIds)) {
            $rawIds = explode(',', $rawIds);
        }
        $ids = is_array($rawIds) ? array_filter(array_map('intval', $rawIds)) : [];

        if (empty($ids)) {
            return response()->json(['ok' => false, 'message' => 'Please select at least one customer.'], 422);
        }

        $customers = Customer::query()
            ->whereIn('id', $ids)
            ->visibleTo($request->user())
            ->with(['assignee', 'activities'])
            ->orderBy('id', 'desc')
            ->get();

        if ($customers->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'No accessible customers found.'], 404);
        }

        $headers = ['Date', 'Name', 'City', 'Mobile Number', 'Leads Status', 'Feedback', 'Amount Received', 'Payment Mode'];
        $rows = [];

        foreach ($customers as $c) {
            $date = $c->fieldValue('date') ?: ($c->created_at ? $c->created_at->format('d-m-Y') : '');
            $name = trim((string) $c->name);
            $city = trim((string) ($c->city ?: $c->fieldValue('city')));
            $phone = trim((string) ($c->phone ?: $c->fieldValue('phone_no')));
            $status = trim((string) ($c->fieldValue('leads_status') ?: $c->status));

            // Feedback: strictly customer note only (no vehicle or status logs)
            $feedback = trim((string) $c->notes);
            if ($feedback === '') {
                $userNote = $c->activities
                    ->where('type', 'note')
                    ->first(function ($act) {
                        $b = trim((string) $act->body);
                        return $b !== '' && ! str_starts_with($b, 'Status updated to');
                    })?->body;
                $feedback = trim((string) ($userNote ?: ($c->fieldValue('notes') ?: ($c->fieldValue('note') ?: ($c->fieldValue('feedback') ?: '')))));
            }

            // Only show Amount Received (sell price) and Payment Mode when status is success / confirmed / converted
            $statusNorm = strtolower(trim(str_replace(['_', '-'], ' ', (string) $status)));
            $isSuccess = in_array($statusNorm, ['success', 'successful', 'confirmed', 'converted', 'won', 'completed', 'done', 'paid'], true);

            if ($isSuccess) {
                $amountReceived = (string) ($c->fieldValue('amount_received') ?: ($c->fieldValue('seal_price') ?: ($c->fieldValue('sell_price') ?: ($c->fieldValue('mrp') ?: ''))));
                $rawPaymentMode = trim((string) ($c->fieldValue('payment_mode') ?: ($c->fieldValue('payment_type') ?: '')));
                $paymentMode = $rawPaymentMode !== '' ? $rawPaymentMode : 'Online';
            } else {
                $amountReceived = '';
                $paymentMode = '';
            }

            $rows[] = [
                'date' => $date,
                'name' => $name,
                'city' => $city,
                'phone' => $phone,
                'status' => $status,
                'feedback' => $feedback,
                'amount_received' => $amountReceived,
                'payment_mode' => $paymentMode,
            ];
        }

        $recipient = trim((string) $request->input('recipient', ''));

        // 1. Build Rich HTML Table matching user's image styling (cyan background header, underlined, black borders)
        $htmlTable = '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse: collapse; mso-table-lspace: 0pt; mso-table-rspace: 0pt; font-family: Calibri, \'Segoe UI\', Arial, sans-serif; font-size: 13px; border: 1px solid #000000; width: 100%; min-width: 720px; background-color: #ffffff;">' . "\n";
        $htmlTable .= '  <thead>' . "\n";
        $htmlTable .= '    <tr style="background-color: #8fe3eb;">' . "\n";
        foreach ($headers as $h) {
            $htmlTable .= '      <th style="background-color: #8fe3eb; background: #8fe3eb; border: 1px solid #000000; padding: 7px 10px; text-decoration: underline; font-weight: bold; color: #000000; text-align: left; vertical-align: middle;">' . htmlspecialchars($h) . '</th>' . "\n";
        }
        $htmlTable .= '    </tr>' . "\n";
        $htmlTable .= '  </thead>' . "\n";
        $htmlTable .= '  <tbody>' . "\n";
        foreach ($rows as $r) {
            $htmlTable .= '    <tr style="background-color: #ffffff;">' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000; white-space: nowrap;">' . htmlspecialchars($r['date']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; font-weight: bold; color: #000000;">' . htmlspecialchars($r['name']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000;">' . htmlspecialchars($r['city']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000; white-space: nowrap;">' . htmlspecialchars($r['phone']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000;">' . htmlspecialchars($r['status']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000;">' . htmlspecialchars($r['feedback']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000; text-align: right;">' . htmlspecialchars($r['amount_received']) . '</td>' . "\n";
            $htmlTable .= '      <td style="border: 1px solid #000000; padding: 6px 10px; color: #000000;">' . htmlspecialchars($r['payment_mode']) . '</td>' . "\n";
            $htmlTable .= '    </tr>' . "\n";
        }
        $htmlTable .= '  </tbody>' . "\n";
        $htmlTable .= '</table>';

        // 2. Clean, beautifully structured lead summary for Gmail body
        $leadCards = [];
        $idx = 1;
        foreach ($rows as $r) {
            $lines = [];
            $lines[] = "[Lead {$idx}] " . ($r['name'] ?: 'Customer') . " (" . ($r['phone'] ?: 'No Phone') . ")";
            $lines[] = "  • Date: " . ($r['date'] ?: '-') . "  |  City: " . ($r['city'] ?: '-') . "  |  Status: " . ($r['status'] ?: '-');
            if ($r['feedback'] !== '') {
                $lines[] = "  • Feedback: " . $r['feedback'];
            }
            if ($r['amount_received'] !== '' || $r['payment_mode'] !== '') {
                $lines[] = "  • Amount: " . ($r['amount_received'] ?: '-') . "  |  Mode: " . ($r['payment_mode'] ?: '-');
            }
            $leadCards[] = implode("\n", $lines);
            $idx++;
        }

        $subject = "Customer Leads Report (" . count($rows) . " Records) - " . now()->format('d M Y');

        $fullBody = "Dear Team,\n\n"
            . "👉 [PASTE TABLE HERE: Press Ctrl + V to insert the colored Excel table]\n\n"
            . "--------------------------------------------------\n"
            . implode("\n--------------------------------------------------\n", $leadCards) . "\n"
            . "--------------------------------------------------\n\n"
            . "Regards,\nCRM";

        $gmailUrl = "https://mail.google.com/mail/?view=cm&fs=1"
            . ($recipient !== '' ? "&to=" . rawurlencode($recipient) : "&to=")
            . "&su=" . rawurlencode($subject)
            . "&body=" . rawurlencode($fullBody);

        return response()->json([
            'ok' => true,
            'count' => count($rows),
            'subject' => $subject,
            'recipient' => $recipient,
            'gmail_url' => $gmailUrl,
            'html_table' => $htmlTable,
            'rows' => $rows,
        ]);
    }

    private function formFieldsFor(Request $request, string $pipeline = 'crm')
    {
        $formFields = $this->fields->formFields($pipeline);
        if ($pipeline === 'call_crm' || ! $request->user()->canAssignUsers()) {
            $formFields = $formFields->reject(fn ($field) => $field->key === 'assigned_to')->values();
        }

        return $formFields;
    }

    private function mappedCustomers(Request $request)
    {
        return Customer::query()->visibleTo($request->user());
    }

    private function authorizeMapped(Request $request, Customer $customer): void
    {
        abort_unless($customer->accessibleBy($request->user()), 403);
    }

    private function applyAssignment(Request $request, array $core, ?Customer $customer = null): array
    {
        if ($customer?->isCallCrm() || ($core['pipeline'] ?? null) === 'call_crm') {
            $core['assigned_to'] = null;
            return $core;
        }

        if ($request->user()->canAssignUsers()) {
            return $core;
        }

        $core['assigned_to'] = $customer?->assigned_to ?: $request->user()->id;

        return $core;
    }

    private function getPincodeDirectory()
    {
        if (Schema::hasTable('pincodes')) {
            try {
                return Pincode::whereNotNull('pincode')
                    ->where('pincode', '!=', '')
                    ->orderBy('pincode')
                    ->get(['pincode', 'area', 'city'])
                    ->values();
            } catch (\Throwable $e) {}
        }

        return collect();
    }
}
