<?php

namespace App\Models;

use App\Enum\CacheKey;
use App\Enum\ChatMembershipContext;
use App\Enum\PartnerBillDetailStatus;
use App\Enum\PartnerBillPriceIncreaseRequestStatus;
use App\Enum\PartnerBillStatus;
use App\Enum\StatisticType;
use App\Services\PartnerBillJobScheduler;
use App\Services\PartnerBillNotificationService;
use App\Services\PartnerWidgetCacheService;
use App\Settings\PartnerSettings;
use App\Settings\VatSettings;
use Carbon\CarbonImmutable;
use Cmgmyr\Messenger\Models\Participant;
use Cmgmyr\Messenger\Models\Thread;
use Codebyray\ReviewRateable\Models\Review;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property int $id
 * @property string $code
 * @property string $address
 * @property int|null $location_id
 * @property string $phone
 * @property CarbonImmutable|null $date
 * @property CarbonImmutable|null $start_time
 * @property CarbonImmutable|null $end_time
 * @property float|null $total
 * @property float|null $final_total
 * @property int|null $event_id
 * @property string|null $custom_event
 * @property int|null $client_id
 * @property int|null $partner_id
 * @property int|null $category_id
 * @property string|null $note
 * @property bool $requires_invoice
 * @property PartnerBillStatus $status
 * @property bool $is_accept
 * @property CarbonImmutable|null $completion_reminder_started_at
 * @property int|null $thread_id
 * @property int|null $voucher_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, Activity> $activities
 * @property-read int|null $activities_count
 * @property-read PartnerCategory|null $category
 * @property-read User|null $client
 * @property-read Collection<int, PartnerBillDetail> $details
 * @property-read int|null $details_count
 * @property-read Event|null $event
 * @property-read Location|null $location
 * @property-read MediaCollection<int, Media> $media
 * @property-read int|null $media_count
 * @property-read Partner|null $partner
 * @property-read Review|null $review
 * @property-read Thread|null $thread
 * @property-read Voucher|null $voucher
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereClientId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereCustomEvent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereEndTime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereEventId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereFinalTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereLocationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill wherePartnerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereStartTime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereThreadId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PartnerBill whereVoucherId($value)
 *
 * @mixin \Eloquent
 */
class PartnerBill extends Model implements HasMedia
{
    use InteractsWithMedia, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'address',
        'location_id',
        'phone',
        'date',
        'start_time',
        'end_time',
        'total',
        'final_total',
        'event_id',
        'custom_event',
        'client_id',
        'partner_id',
        'category_id',
        'note',
        'requires_invoice',
        'status',
        'is_accept',
        'completion_reminder_started_at',
        'thread_id',
        'voucher_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected $casts = [
        'date' => 'datetime',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'total' => 'float',
        'final_total' => 'float',
        'requires_invoice' => 'boolean',
        'status' => PartnerBillStatus::class,
        'is_accept' => 'boolean',
        'completion_reminder_started_at' => 'datetime',
    ];

    /**
     * Summary of getActivitylogOptions
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnlyDirty();
    }

    /**
     * Register media collections
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('booking_photos')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/jpg', 'image/webp']);

        $this->addMediaCollection('arrival_photo')
            ->singleFile() // Only allow 1 file
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/jpg', 'image/webp']);

        $this->addMediaCollection('completion_photo')
            ->singleFile() // Only allow 1 file
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/jpg', 'image/webp']);
    }

    // model boot method
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($partnerBill) {
            $partnerBill->code = 'PB'.date('Ymd').rand(1000, 9999);
        });

        static::created(function ($partnerBill) {
            static::handleBillCreated($partnerBill);
        });

        static::updated(function ($partnerBill) {
            if ($partnerBill->wasChanged('status')) {
                match ($partnerBill->status) {
                    PartnerBillStatus::COMPLETED => static::handleCompletedStatus($partnerBill),
                    PartnerBillStatus::CANCELLED => static::handleCancelledStatus($partnerBill),
                    PartnerBillStatus::CONFIRMED => static::handleConfirmedStatus($partnerBill),
                    PartnerBillStatus::PENDING => static::handlePendingStatus($partnerBill),
                    PartnerBillStatus::IN_JOB => static::handleInJobStatus($partnerBill),
                    PartnerBillStatus::EXPIRED => static::handleExpiredStatus($partnerBill),
                    default => null,
                };

                if (in_array($partnerBill->status, [
                    PartnerBillStatus::COMPLETED,
                    PartnerBillStatus::CANCELLED,
                    PartnerBillStatus::EXPIRED,
                ], true)) {
                    $partnerBill->priceIncreaseRequests()
                        ->where('status', PartnerBillPriceIncreaseRequestStatus::Pending->value)
                        ->update([
                            'status' => PartnerBillPriceIncreaseRequestStatus::Cancelled->value,
                            'responded_at' => now(),
                        ]);
                }
            }

            // Clear widget caches when bill is updated
            if ($partnerBill->partner_id) {
                PartnerWidgetCacheService::clearPartnerCaches($partnerBill->partner_id);
            }
        });
    }

    /**
     * Handle bill created event
     */
    protected static function handleBillCreated(PartnerBill $partnerBill): void
    {
        // $superAdmin = User::whereName('Super Admin')->first();
        $admin = User::whereName('Admin')->first();
        $mailService = new PartnerBillNotificationService;
        $mailService->sendOrderReceivedNotification($partnerBill);

        $clientId = $partnerBill->client_id;
        $clientName = $partnerBill->client ? $partnerBill->client->name : 'Khách hàng';

        $stats = Statistical::whereUserId($clientId)
            ->whereMetricsName(StatisticType::ORDERS_PLACED->value)
            ->first();

        // Update client statistics
        if ($stats) {
            $stats->metrics_value = (int) $stats->metrics_value + 1;
            $stats->save();
        }

        // create thread for communication
        $partnerCategoryName = $partnerBill->category ? $partnerBill->category->name : 'General';
        $thread = Thread::create([
            'subject' => "$clientName - $partnerCategoryName",
        ]);

        try {
            $adminParticipant = new Participant([
                'thread_id' => $thread->id,
                'user_id' => $admin->id, // system user
                'last_read' => now(),
            ]);
            $adminParticipant->membership_context = ChatMembershipContext::System->value;
            $adminParticipant->save();

            $clientParticipant = new Participant([
                'thread_id' => $thread->id,
                'user_id' => $partnerBill->client_id,
                'last_read' => null,
            ]);
            $clientParticipant->membership_context = ChatMembershipContext::Client->value;
            $clientParticipant->save();
        } catch (\Throwable $th) {
            Log::error('From PartnerBill.php', ['message' => $th->getMessage(), 'exception' => $th]);
        }

        $partnerBill->thread_id = $thread->id;
        $partnerBill->saveQuietly();

        app(PartnerBillJobScheduler::class)->scheduleFirstCheck($partnerBill);
        app(PartnerBillJobScheduler::class)->scheduleExpirationCheck($partnerBill);
    }

    /**
     * Handle pending bill status
     */
    protected static function handlePendingStatus(PartnerBill $partnerBill): void
    {
        // if admin rollback to pending from confirmed or in_job
        if ($partnerBill->thread_id) {
            $thread = Thread::find($partnerBill->thread_id);
            if ($thread) {
                $thread->delete();
                $partnerBill->thread_id = null;
            }

            $partnerBill->total = null;
            $partnerBill->final_total = null;
            $partnerBill->partner_id = null;
            $partnerBill->is_accept = false;
            $partnerBill->saveQuietly();
        }
    }

    /**
     * Handle completed bill status
     */
    protected static function handleCompletedStatus(PartnerBill $partnerBill): void
    {
        $partnerId = $partnerBill->partner_id;
        $clientId = $partnerBill->client_id;
        $finalTotal = $partnerBill->final_total;

        /** @var Statistical|null $partnerStats */
        $partnerStats = Statistical::where('user_id', $partnerId)
            ->whereIn('metrics_name', [
                StatisticType::REVENUE_GENERATED->value,
                StatisticType::NUMBER_CUSTOMER->value,
                StatisticType::COMPLETED_ORDERS->value,
            ])
            ->get()
            ->keyBy('metrics_name');

        // Update partner statistics
        /** @var Statistical|null $stat */
        if ($stat = $partnerStats->get(StatisticType::REVENUE_GENERATED->value)) {
            $stat->metrics_value = (float) $stat->metrics_value + (float) $finalTotal;
            $stat->save();
        }

        /** @var Statistical|null $stat */
        if ($stat = $partnerStats->get(StatisticType::NUMBER_CUSTOMER->value)) {
            $stat->metrics_value = (int) $stat->metrics_value + 1;
            $stat->save();
        }

        /** @var Statistical|null $stat */
        if ($stat = $partnerStats->get(StatisticType::COMPLETED_ORDERS->value)) {
            $stat->metrics_value = (int) $stat->metrics_value + 1;
            $stat->save();
        }

        // Fetch all relevant statistics in one query for client
        $clientStats = Statistical::where('user_id', $clientId)
            ->whereIn('metrics_name', [
                StatisticType::TOTAL_SPENT->value,
                StatisticType::COMPLETED_ORDERS->value,
            ])
            ->get()
            ->keyBy('metrics_name');

        // Update client statistics
        /** @var Statistical|null $stat */
        if ($stat = $clientStats->get(StatisticType::TOTAL_SPENT->value)) {
            $stat->metrics_value = (float) $stat->metrics_value + (float) $finalTotal;
            $stat->save();
        }

        /** @var Statistical|null $stat */
        if ($stat = $clientStats->get(StatisticType::COMPLETED_ORDERS->value)) {
            $stat->metrics_value = (int) $stat->metrics_value + 1;
            $stat->save();
        }

        $thread = Thread::find($partnerBill->thread_id);
        if ($thread) {
            $thread->delete();
        }

        // with draw to partner balance
        $user = Partner::find($partnerId);
        $feeBreakdown = $partnerBill->platformFeeBreakdown();
        $withdrawAmount = $feeBreakdown['total'];
        $reason = $feeBreakdown['vat'] > 0
            ? 'Thu phí nền tảng (đã gồm VAT '.$feeBreakdown['vat_percentage'].'%) show mã: '.$partnerBill->code
            : 'Thu phí nền tảng show mã: '.$partnerBill->code;

        $id = date('YmdHis').rand(1000, 9999) + $partnerBill->id + rand(100, 999);
        $old_balance = $user->balanceInt;
        $transaction = $user->forceWithdraw($withdrawAmount, ['transaction_codes' => $id, 'reason' => $reason, 'old_balance' => $old_balance]);
        $new_balance = $user->balanceInt;
        $transaction->meta = array_merge($transaction->meta ?? [], [
            'new_balance' => $new_balance,
            'platform_fee' => $feeBreakdown['fee'],
            'vat_percentage' => $feeBreakdown['vat_percentage'],
            'vat_amount' => $feeBreakdown['vat'],
        ]);
        $transaction->save();

        $voucher = $partnerBill->voucher;
        if ($voucher) {
            $discountAmount = $voucher->getDiscountAmount($partnerBill->total);
            $transId = date('YmdHis').rand(1000, 9999) + $partnerBill->id + rand(100, 999) + $partnerBill->voucher_id;
            $oldBalance = $user->balanceInt;
            $transaction = $user->deposit($discountAmount, ['transaction_codes' => $transId, 'reason' => 'Hoàn tiền voucher: '.$voucher->code.' - Show: '.$partnerBill->code, 'old_balance' => $oldBalance]);
            $newBalance = $user->balanceInt;
            $transaction->meta = array_merge($transaction->meta ?? [], [
                'new_balance' => $newBalance,
            ]);
            $transaction->save();
        }
    }

    /**
     * Handle cancelled bill status
     */
    protected static function handleCancelledStatus(PartnerBill $partnerBill): void
    {
        $partnerId = $partnerBill->partner_id;
        $clientId = $partnerBill->client_id;

        // Fetch all relevant statistics for both partner and client in one query
        $allStats = Statistical::whereIn('user_id', [$partnerId, $clientId])
            ->whereIn('metrics_name', [
                StatisticType::ORDERS_PLACED->value,
                StatisticType::COMPLETED_ORDERS->value,
                StatisticType::CANCELLED_ORDERS_PERCENTAGE->value,
            ])
            ->get()
            ->groupBy('user_id');

        // Update bill details status to cancelled
        PartnerBillDetail::where('partner_bill_id', $partnerBill->id)
            ->update(['status' => PartnerBillDetailStatus::CANCELLED]);

        // Update cancelled orders percentage statistic for both partner and client
        foreach ([$partnerId, $clientId] as $userId) {
            $userStats = $allStats->get($userId);
            if (! $userStats) {
                continue;
            }

            $userStatsKeyed = $userStats->keyBy('metrics_name');

            $totalOrdersStat = $userStatsKeyed->get(StatisticType::ORDERS_PLACED->value);
            $completedOrdersStat = $userStatsKeyed->get(StatisticType::COMPLETED_ORDERS->value);
            $cancelledOrdersPercentageStat = $userStatsKeyed->get(StatisticType::CANCELLED_ORDERS_PERCENTAGE->value);

            if ($cancelledOrdersPercentageStat) {
                $totalOrders = $totalOrdersStat ? (float) $totalOrdersStat->metrics_value : 0;
                $completedOrders = $completedOrdersStat ? (float) $completedOrdersStat->metrics_value : 0;

                $cancelledOrders = max($totalOrders - $completedOrders, 0);
                $cancelledPercentage = $totalOrders > 0 ? round(($cancelledOrders / $totalOrders) * 100, 2) : 0;

                $cancelledOrdersPercentageStat->metrics_value = $cancelledPercentage;
                $cancelledOrdersPercentageStat->save();
            }
        }

        $thread = Thread::find($partnerBill->thread_id);
        if ($thread) {
            $thread->delete();
        }
    }

    /**
     * Handle confirmed bill status
     */
    protected static function handleConfirmedStatus(PartnerBill $partnerBill): void
    {
        Cache::forget(CacheKey::THREAD_PARTICIPANT->value."{$partnerBill->thread_id}");
        $participant = new Participant([
            'thread_id' => $partnerBill->thread_id,
            'user_id' => $partnerBill->partner_id,
            'last_read' => null,
        ]);
        $participant->membership_context = ChatMembershipContext::Partner->value;
        $participant->save();

        PartnerBillDetail::where('partner_bill_id', $partnerBill->id)
            ->where('status', '!=', PartnerBillDetailStatus::CLOSED)
            ->update(['status' => PartnerBillDetailStatus::CANCELLED]);

        $notificationService = new PartnerBillNotificationService;
        $notificationService->sendOrderConfirmedNotification($partnerBill);

        app(PartnerBillJobScheduler::class)->scheduleFirstCheck($partnerBill);
        app(PartnerBillJobScheduler::class)->scheduleCompletionReminder($partnerBill);
    }

    /**
     * Handle in job bill status
     */
    protected static function handleInJobStatus(PartnerBill $partnerBill): void
    {
        $notificationService = new PartnerBillNotificationService;
        $notificationService->sendOrderInJobNotification($partnerBill);

        app(PartnerBillJobScheduler::class)->scheduleCompletionReminder($partnerBill);
    }

    /**
     * Handle expired bill status
     */
    protected static function handleExpiredStatus(PartnerBill $partnerBill): void
    {
        $thread = Thread::find($partnerBill->thread_id);
        if ($thread) {
            $thread->delete();
        }

        // Update bill details status to cancelled
        PartnerBillDetail::where('partner_bill_id', $partnerBill->id)
            ->update(['status' => PartnerBillDetailStatus::CANCELLED]);
    }

    // model helpers method
    /**
     * Platform fee charged to the partner on completion: the fee itself, the VAT on that fee, and their sum.
     *
     * @return array{fee: int, vat_percentage: int, vat: int, total: int}
     */
    public function platformFeeBreakdown(): array
    {
        $feePercentage = (int) app(PartnerSettings::class)->fee_percentage;
        $vatPercentage = (int) app(VatSettings::class)->percentage;

        $fee = (int) floor((float) $this->total * ($feePercentage / 100));
        $vat = (int) floor($fee * ($vatPercentage / 100));

        return [
            'fee' => $fee,
            'vat_percentage' => $vatPercentage,
            'vat' => $vat,
            'total' => $fee + $vat,
        ];
    }

    public function isPaid(): bool
    {
        return $this->status === PartnerBillStatus::COMPLETED;
    }

    public function isCancelled(): bool
    {
        return $this->status === PartnerBillStatus::CANCELLED;
    }

    public function isPending(): bool
    {
        return $this->status === PartnerBillStatus::PENDING;
    }

    // model relationship
    public function details()
    {
        return $this->hasMany(PartnerBillDetail::class);
    }

    public function accessories(): HasMany
    {
        return $this->hasMany(PartnerBillAccessory::class);
    }

    public function priceIncreaseRequests(): HasMany
    {
        return $this->hasMany(PartnerBillPriceIncreaseRequest::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function client()
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function category()
    {
        return $this->belongsTo(PartnerCategory::class, 'category_id');
    }

    public function location()
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function thread()
    {
        return $this->belongsTo(Thread::class, 'thread_id');
    }

    public function voucher()
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    public function review()
    {
        return $this->hasOne(Review::class, 'partner_bill_id');
    }
}
