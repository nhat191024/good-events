<?php

namespace App\Http\Controllers\Api\Partner;

use App\Enum\CacheKey;
use App\Enum\PartnerBillDetailStatus;
use App\Enum\PartnerBillStatus;
use App\Http\Controllers\Api\Concerns\PaginatesApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Partner\PartnerBillResource;
use App\Http\Resources\Api\Partner\RealtimePartnerBillCollection;
use App\Http\Resources\Api\PartnerBillPriceIncreaseRequestResource;
use App\Models\PartnerBill;
use App\Models\PartnerBillDetail;
use App\Models\PartnerService;
use App\Models\User;
use App\Services\PartnerBillWorkflowService;
use App\Settings\PartnerSettings;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class BillController extends Controller
{
    use PaginatesApi;

    private const int DEFAULT_PER_PAGE = 5;

    private const int MAX_PER_PAGE = 50;

    /**
     * GET /api/partner/bills/realtime
     *
     * Query: search, date_filter, category_id
     * Response: { partner_bills, available_categories, last_updated }
     *
     * @return JsonResponse
     */
    public function realtime(Request $request)
    {
        $user = $request->user();
        if (! $user || ! $user->partnerServices()->exists()) {
            return response()->json([
                'partner_bills' => [],
                'broadcast_channels' => [],
            ]);
        }

        $partnerServices = Cache::tags([CacheKey::PARTNER_SERVICES->value])->rememberForever(CacheKey::PARTNER_SERVICES->value."_api_user_{$user->id}", function () use ($user) {
            return PartnerService::where('user_id', $user->id)
                ->where('status', 'approved')
                ->select('id', 'category_id', 'status')
                ->with('category:id,name')
                ->get();
        });

        $categoryIds = $partnerServices->pluck('category_id')->unique()->toArray();
        $categoriesMap = $partnerServices
            ->filter(fn ($service) => $service->category !== null)
            ->pluck('category', 'category.id')
            ->unique('id');

        $locationIds = $this->resolvePartnerServiceAreaIds($user);
        $broadcastChannels = [$this->partnerOrderBroadcastChannelName($user)];

        if (empty($categoryIds)) {
            return response()->json([
                'partner_bills' => [
                    'data' => [],
                    'meta' => [
                        'current_page' => 1,
                        'per_page' => $this->resolvePerPage($request, self::DEFAULT_PER_PAGE),
                        'total' => 0,
                        'last_page' => 1,
                    ],
                ],
                'broadcast_channels' => $broadcastChannels,
                'last_updated' => now()->format('H:i:s'),
            ]);
        }

        $query = PartnerBill::whereIn('category_id', $categoryIds)
            ->with([
                'client:id,name,email,avatar,created_at',
                'client.partnerProfile:id,user_id,partner_name',
                'event:id,name',
                'category' => fn ($q) => $q->withTrashed()->with('media'),
                'media',
                'accessories',
            ])
            ->where('status', PartnerBillStatus::PENDING)
            ->where(function ($query) use ($user) {
                $query->whereNull('client_id')
                    ->orWhere('client_id', '!=', $user->id);
            })
            ->whereDoesntHave('details', function ($query) use ($user) {
                $query->where('partner_id', $user->id);
            });

        if (! empty($locationIds)) {
            $query->whereIn('location_id', $locationIds);
        }

        $this->applyFilters($query, $request, true);

        $perPage = $this->resolvePerPage($request, self::DEFAULT_PER_PAGE);
        $page = max(1, (int) $request->query('page', 1));

        $paginator = $query->latest()->simplePaginate($perPage, ['*'], 'page', $page);
        $hasMorePages = $paginator->hasMorePages();
        $estimatedTotal = (($paginator->currentPage() - 1) * $paginator->perPage())
            + $paginator->count()
            + ($hasMorePages ? 1 : 0);
        $estimatedLastPage = $hasMorePages
            ? $paginator->currentPage() + 1
            : $paginator->currentPage();

        $paginator->getCollection()->each(function ($bill) use ($categoriesMap) {
            if (isset($categoriesMap[$bill->category_id])) {
                $bill->setRelation('category', $categoriesMap[$bill->category_id]);
            }
        });

        return response()->json([
            'partner_bills' => [
                'data' => RealtimePartnerBillCollection::make($paginator->items())->resolve(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $estimatedTotal,
                    'last_page' => $estimatedLastPage,
                    'has_more_pages' => $hasMorePages,
                ],
            ],
            'broadcast_channels' => $broadcastChannels,
            'last_updated' => now()->format('H:i:s'),
        ]);
    }

    /**
     * POST /api/partner/bills/{bill}/accept
     *
     * Body: price
     * Response: { success: true } or { message }
     *
     * @return JsonResponse
     */
    public function accept(Request $request, PartnerBill $bill)
    {
        $request->validate([
            'price' => ['required', 'numeric', 'min:1'],
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.', 'code' => 'UNAUTHENTICATED'], 401);
        }

        if ((int) $bill->client_id === (int) $user->id) {
            return response()->json([
                'message' => __('partner/bill.self_order_not_allowed'),
                'code' => 'SELF_ORDER_NOT_ALLOWED',
            ], 403);
        }

        if (! $user->can_accept_shows) {
            return response()->json(['message' => 'Not allowed to accept orders.', 'code' => 'NOT_ALLOWED_TO_ACCEPT_ORDERS'], 403);
        }

        $balance = $user->balanceInt;
        $minimumBalance = app(PartnerSettings::class)->minimum_balance;
        if ($balance < $minimumBalance) {
            return response()->json(['message' => 'Insufficient balance.', 'code' => 'INSUFFICIENT_BALANCE'], 422);
        }

        if ($bill->status !== PartnerBillStatus::PENDING) {
            return response()->json(['message' => 'Order is not pending.', 'code' => 'ORDER_NOT_PENDING'], 422);
        }

        if (! $this->canReceiveBill($user, $bill)) {
            return response()->json(['message' => 'Order is outside your service areas.', 'code' => 'ORDER_OUTSIDE_SERVICE_AREAS'], 403);
        }

        PartnerBillDetail::create([
            'partner_bill_id' => $bill->id,
            'partner_id' => $user->id,
            'total' => $request->input('price'),
            'status' => PartnerBillDetailStatus::NEW,
        ]);

        return response()->json(['success' => true]);
    }

    /**
     * POST /api/partner/bills/{bill}/accept-order
     *
     * Response: { success: true } or { message }
     */
    public function acceptOrder(Request $request, PartnerBill $bill): JsonResponse
    {
        if ((int) $bill->partner_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if (! in_array($bill->status, [PartnerBillStatus::CONFIRMED, PartnerBillStatus::IN_JOB], true)) {
            return response()->json(['message' => 'Order must be confirmed before accepting.'], 422);
        }

        $bill->update(['is_accept' => true]);

        return response()->json(['success' => true]);
    }

    /**
     * GET /api/partner/bills/history
     *
     * Query: search, date_filter, is_accept, updated_at, sort, page, per_page
     * Response: { bills: PartnerBillResource[] (paginated) }
     *
     * @return JsonResponse
     */
    public function history(Request $request)
    {
        $query = PartnerBill::query()
            ->wherePartnerId(auth()->id())
            ->whereIn('status', [
                PartnerBillStatus::COMPLETED,
                PartnerBillStatus::EXPIRED,
                PartnerBillStatus::CANCELLED,
            ])
            ->with([
                'client',
                'category' => fn ($q) => $q->withTrashed(),
                'event',
                'accessories',
                'details' => function ($q) {
                    $q->where('partner_id', auth()->id());
                },
            ])
            ->withExists('review');

        $this->applyFilters($query, $request, false);

        $perPage = $this->resolvePerPage($request, self::DEFAULT_PER_PAGE);
        $page = max(1, (int) $request->query('page', 1));

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json(
            $this->paginatedData($paginator, PartnerBillResource::class)
        );
    }

    /**
     * GET /api/partner/bills/{status}
     *
     * Param: status = pending | confirmed
     * Query: search, date_filter, is_accept, updated_at, sort, page, per_page
     * Response: { bills: PartnerBillResource[] (paginated) }
     *
     * @return JsonResponse
     */
    public function list(Request $request, string $status)
    {
        $query = PartnerBill::query();

        if ($status === 'pending') {
            $query->where('status', PartnerBillStatus::PENDING)
                ->whereHas('details', function ($query) {
                    $query->where('partner_id', auth()->id())
                        ->whereStatus(PartnerBillDetailStatus::NEW);
                })
                ->with([
                    'client',
                    'category' => fn ($q) => $q->withTrashed(),
                    'event',
                    'accessories',
                    'details' => function ($query) {
                        $query->where('partner_id', auth()->id())
                            ->whereStatus(PartnerBillDetailStatus::NEW);
                    },
                ]);
        } else {
            $query->whereIn('status', [
                PartnerBillStatus::CONFIRMED,
                PartnerBillStatus::IN_JOB,
            ])
                ->whereHas('details', function ($query) {
                    $query->where('partner_id', auth()->id())
                        ->whereStatus(PartnerBillDetailStatus::CLOSED);
                })
                ->with([
                    'client',
                    'category' => fn ($q) => $q->withTrashed(),
                    'event',
                    'accessories',
                    'details' => function ($query) {
                        $query->where('partner_id', auth()->id());
                    },
                ]);
        }

        $this->applyFilters($query, $request, false);

        $perPage = $this->resolvePerPage($request, self::DEFAULT_PER_PAGE);
        $page = max(1, (int) $request->query('page', 1));

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json(
            $this->paginatedData($paginator, PartnerBillResource::class),
        );
    }

    /**
     * GET /api/partner/bills/{bill}
     *
     * Response: { bill: PartnerBillResource }
     *
     * @return JsonResponse
     */
    public function show(Request $request, PartnerBill $bill)
    {
        if (! $this->canAccessBill($bill)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $bill->load(['client', 'category' => fn ($q) => $q->withTrashed(), 'event', 'accessories', 'details' => function ($q) {
            $q->where('partner_id', auth()->id());
        }]);

        return response()->json([
            'bill' => new PartnerBillResource($bill),
        ]);
    }

    public function priceIncreaseRequests(Request $request, PartnerBill $bill): JsonResponse
    {
        if ((int) $bill->partner_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $priceIncreaseRequests = $bill->priceIncreaseRequests()
            ->latest()
            ->paginate($this->resolvePerPage($request, 20));

        return response()->json([
            'price_increase_requests' => $this->paginatedData(
                $priceIncreaseRequests,
                PartnerBillPriceIncreaseRequestResource::class,
            ),
        ]);
    }

    /**
     * GET /api/partner/bills/{bill}/review
     *
     * Response: { review: object|null }
     *
     * @return JsonResponse
     */
    public function review(Request $request, PartnerBill $bill)
    {
        if (! $this->canAccessBill($bill)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $review = $bill->review()
            ->with('ratings')
            ->first();

        if (! $review) {
            return response()->json([
                'review' => null,
            ]);
        }

        $ratings = $review->ratings->mapWithKeys(fn ($rating) => [
            $rating->key => (int) $rating->value,
        ]);

        return response()->json([
            'review' => [
                'id' => $review->id,
                'rating' => $ratings->get('rating') ?? $ratings->get('overall'),
                'comment' => $review->review,
                'recommend' => (bool) $review->recommend,
                'created_at' => Carbon::parse($review->created_at)->format('H:i:s d-m-Y'),
            ],
        ]);
    }

    /**
     * POST /api/partner/bills/{bill}/mark-in-job (multipart/form-data)
     *
     * Body: arrival_photo (image)
     * Response: { success: true }
     *
     * @return JsonResponse
     */
    public function markInJob(Request $request, PartnerBill $bill)
    {
        if (! $bill->details()->where('partner_id', auth()->id())->exists()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if (app(PartnerBillWorkflowService::class)->isActionLocked((int) auth()->id(), $bill)) {
            return response()->json([
                'message' => 'Complete overdue orders before checking in or out of other orders.',
                'code' => 'PARTNER_WORKFLOW_LOCKED',
            ], 403);
        }

        if ($bill->status !== PartnerBillStatus::CONFIRMED) {
            return response()->json(['message' => 'Order must be confirmed.', 'status' => $bill->status], 422);
        }

        $request->validate([
            'arrival_photo' => 'required|image|max:20480|mimes:jpeg,png,jpg,webp',
        ]);

        if ($request->hasFile('arrival_photo')) {
            $file = $request->file('arrival_photo');
            $bill->addMedia($file->getRealPath())
                ->usingName('Arrival Photo - '.$bill->code)
                ->usingFileName($file->getClientOriginalName())
                ->toMediaCollection('arrival_photo');
        }

        $bill->status = PartnerBillStatus::IN_JOB;
        $bill->save();

        return response()->json(['success' => true]);
    }

    /**
     * POST /api/partner/bills/{bill}/complete
     *
     * Response: { success: true }
     *
     * @return JsonResponse
     */
    public function complete(Request $request, PartnerBill $bill)
    {
        if (! $bill->details()->where('partner_id', auth()->id())->exists()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if (app(PartnerBillWorkflowService::class)->isActionLocked((int) auth()->id(), $bill)) {
            return response()->json([
                'message' => 'Complete overdue orders before checking in or out of other orders.',
                'code' => 'PARTNER_WORKFLOW_LOCKED',
            ], 403);
        }

        if ($bill->status !== PartnerBillStatus::IN_JOB) {
            return response()->json(['message' => 'Order must be in job.'], 422);
        }

        // $request->validate([
        //     'completion_photo' => 'required|image|max:20480|mimes:jpeg,png,jpg,webp',
        // ]);

        if ($request->hasFile('completion_photo')) {
            $file = $request->file('completion_photo');
            $bill->addMedia($file->getRealPath())
                ->usingName('Completion Photo - '.$bill->code)
                ->usingFileName($file->getClientOriginalName())
                ->toMediaCollection('completion_photo');
        }

        $user = auth()->user();
        $balance = $user->balanceInt;
        $withdrawAmount = $bill->platformFeeBreakdown()['total'];

        if ($balance < $withdrawAmount) {
            return response()->json(['message' => 'Insufficient balance.'], 422);
        }

        $bill->status = PartnerBillStatus::COMPLETED;
        $bill->save();

        return response()->json(['success' => true]);
    }

    public function cancel(Request $request, PartnerBill $bill)
    {
        if ($bill->status === PartnerBillStatus::IN_JOB || $bill->status === PartnerBillStatus::COMPLETED) {
            return response()->json(['message' => 'Order must be pending to cancel.'], 422);
        }

        if ($bill->status == PartnerBillStatus::PENDING) {
            $billDetail = PartnerBillDetail::where('partner_bill_id', $bill->id)
                ->where('partner_id', auth()->id())
                ->first();
            $billDetail->delete();

            return response()->json(['success' => true]);
        }

        return response()->json(['message' => 'Order might be already accepted or completed.'], 422);
    }

    private function resolvePerPage(Request $request, int $default): int
    {
        $perPage = (int) $request->query('per_page', $default);
        $perPage = max(1, $perPage);

        return min(self::MAX_PER_PAGE, $perPage);
    }

    private function canAccessBill(PartnerBill $bill): bool
    {
        $partnerId = auth()->id();

        if (! $partnerId) {
            return false;
        }

        return (int) $bill->partner_id === (int) $partnerId
            || $bill->details()->where('partner_id', $partnerId)->exists();
    }

    private function resolvePartnerServiceAreaIds($user): array
    {
        return Cache::tags([CacheKey::PARTNER_SERVICE_AREAS->value])
            ->rememberForever(CacheKey::PARTNER_SERVICE_AREAS->value."_{$user->id}", function () use ($user): array {
                return $user->partnerServiceAreas()
                    ->pluck('location_id')
                    ->unique()
                    ->values()
                    ->all();
            });
    }

    /**
     * @return non-empty-string
     */
    private function partnerOrderBroadcastChannelName(User $user): string
    {
        return "private-partner-orders.{$user->id}";
    }

    private function canReceiveBill(User $user, PartnerBill $bill): bool
    {
        if ((int) $bill->client_id === (int) $user->id) {
            return false;
        }

        $isApprovedForCategory = $user->partnerServices()
            ->where('status', 'approved')
            ->where('category_id', $bill->category_id)
            ->exists();

        if (! $isApprovedForCategory) {
            return false;
        }

        $locationIds = $this->resolvePartnerServiceAreaIds($user);

        if (empty($locationIds)) {
            return true;
        }

        return $bill->location_id
            && in_array((int) $bill->location_id, $locationIds, true);
    }

    /**
     * Filter bills by is_accept. Accepts true/false/1/0; other values are ignored.
     *
     * @param  Builder<PartnerBill>  $query
     */
    private function applyAcceptFilter(Builder $query, Request $request): void
    {
        if (! $request->filled('is_accept')) {
            return;
        }

        $isAccept = filter_var($request->query('is_accept'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($isAccept !== null) {
            $query->where('is_accept', $isAccept);
        }
    }

    /**
     * Filter bills updated within a recent window, to surface recent activity.
     * Accepts today, last_24_hours, last_3_days, last_7_days, last_30_days; other values are ignored.
     *
     * @param  Builder<PartnerBill>  $query
     */
    private function applyUpdatedAtFilter(Builder $query, Request $request): void
    {
        $updatedAt = $request->query('updated_at');

        if (! is_string($updatedAt)) {
            return;
        }

        $since = match ($updatedAt) {
            'today' => now()->startOfDay(),
            'last_24_hours' => now()->subDay(),
            'last_3_days' => now()->subDays(3),
            'last_7_days' => now()->subDays(7),
            'last_30_days' => now()->subDays(30),
            default => null,
        };

        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }
    }

    /**
     * Order bills by the price shown to the partner: final_total, or the partner's own quote when not yet set.
     *
     * @param  Builder<PartnerBill>  $query
     * @param  'asc'|'desc'  $direction
     * @return Builder<PartnerBill>
     */
    private function orderByPrice(Builder $query, string $direction): Builder
    {
        return $query
            ->orderByRaw(
                'COALESCE(partner_bills.final_total, (select pbd.total from partner_bill_details as pbd where pbd.partner_bill_id = partner_bills.id and pbd.partner_id = ? limit 1), 0) '.$direction,
                [auth()->id()],
            )
            ->orderBy('partner_bills.id', $direction);
    }

    private function applyFilters($query, Request $request, bool $includesCategoryFilter): void
    {
        $search = trim((string) $request->query('search', ''));
        $dateFilter = $request->query('date_filter', 'all');
        $sortBy = $request->query('sort', 'date_asc');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', '%'.$search.'%')
                    ->orWhere('address', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhereHas('client', function ($clientQuery) use ($search) {
                        $clientQuery->where('name', 'like', '%'.$search.'%');
                    })
                    ->orWhereHas('event', function ($eventQuery) use ($search) {
                        $eventQuery->where('name', 'like', '%'.$search.'%');
                    });
            });
        }

        if ($dateFilter !== 'all') {
            match ($dateFilter) {
                'today' => $query->whereDate('date', today()),
                'tomorrow' => $query->whereDate('date', today()->addDay()),
                'this_week' => $query->whereBetween('date', [now()->startOfWeek(), now()->endOfWeek()]),
                'next_week' => $query->whereBetween('date', [now()->addWeek()->startOfWeek(), now()->addWeek()->endOfWeek()]),
                'this_month' => $query->whereMonth('date', now()->month)->whereYear('date', now()->year),
                default => null,
            };
        }

        if ($includesCategoryFilter && $request->filled('category_id') && $request->query('category_id') !== 'all') {
            $query->where('category_id', $request->query('category_id'));
        }

        if (! $includesCategoryFilter) {
            $this->applyAcceptFilter($query, $request);
            $this->applyUpdatedAtFilter($query, $request);

            match ($sortBy) {
                'oldest' => $query->orderBy('updated_at', 'asc'),
                'newest' => $query->orderByDesc('updated_at'),
                'date_desc' => $query->orderByDesc('date')->orderByDesc('start_time'),
                'price_asc' => $this->orderByPrice($query, 'asc'),
                'price_desc' => $this->orderByPrice($query, 'desc'),
                default => $query->orderBy('date', 'asc')->orderBy('start_time', 'asc'),
            };
        }
    }
}
