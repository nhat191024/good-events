<?php

namespace App\Jobs;

use App\Events\CallUpdated;
use App\Http\Resources\Api\CallResource;
use App\Models\Call;
use App\Services\CallEndService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Applies an Agora "user left channel" event after a grace period.
 */
class HandleAgoraUserLeft implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    public function __construct(
        private readonly string $channel,
        private readonly int $userId,
        private readonly int $sequence,
    ) {
        $this->onQueue('notifications');
    }

    public static function sequenceKey(string $channel, int $userId): string
    {
        return "agora-ncs:sequence:{$channel}:{$userId}";
    }

    public function handle(CallEndService $callEndService): void
    {
        if ((int) Cache::get(self::sequenceKey($this->channel, $this->userId), 0) > $this->sequence) {
            return;
        }

        $call = Call::query()->where('channel', $this->channel)->first();

        if ($call === null || $call->status === Call::STATUS_ENDED) {
            return;
        }

        if ($call->status === Call::STATUS_RINGING) {
            if ((int) $call->initiated_by === $this->userId) {
                $callEndService->end($call, Call::END_REASON_CALLER_DISCONNECTED);
            }

            return;
        }

        $hasLeft = $call->participants()
            ->where('user_id', $this->userId)
            ->whereNull('left_at')
            ->update(['left_at' => now()]) > 0;

        if (! $hasLeft) {
            return;
        }

        if ($call->participants()->whereNull('left_at')->count() <= 1) {
            $callEndService->end($call, Call::END_REASON_COMPLETED);

            return;
        }

        $call->load([
            'initiator:id,name,avatar',
            'invites.user:id,name,avatar',
            'participants.user:id,name,avatar',
        ]);

        CallUpdated::dispatch((new CallResource($call))->toArray(request()));
    }
}
