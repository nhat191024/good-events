<?php

namespace App\Services;

use App\Events\CallUpdated;
use App\Http\Resources\Api\CallResource;
use App\Jobs\SendApnsVoipNotification;
use App\Jobs\SendMessage as SendMessageJob;
use App\Models\Call;
use App\Models\Message;
use App\Models\PushDevice;
use App\Models\User;
use App\Support\ChatMessagePayload;
use Illuminate\Support\Facades\DB;

class CallEndService
{
    public function __construct(
        private readonly ApnsVoipService $apnsVoipService,
        private readonly FCMService $fcmService,
    ) {}

    /**
     * End a call exactly once. Returns false when there was nothing to end.
     *
     * A cancel or timeout that reaches an already answered call is recorded as completed,
     * and a timeout is ignored while the call has not expired yet.
     */
    public function end(Call $call, string $reason, bool $notify = true): bool
    {
        $message = DB::transaction(function () use ($call, $reason): ?Message {
            $lockedCall = Call::query()->lockForUpdate()->findOrFail($call->id);

            if ($lockedCall->status === Call::STATUS_ENDED) {
                return null;
            }

            if ($reason === Call::END_REASON_TIMEOUT && $lockedCall->expires_at->isFuture()) {
                return null;
            }

            $isAnswered = $lockedCall->status === Call::STATUS_ACTIVE;
            $endedAt = now();
            $connectedAt = $lockedCall->participants()
                ->where('user_id', '!=', $lockedCall->initiated_by)
                ->oldest('joined_at')
                ->first()
                ?->joined_at;

            $lockedCall->update([
                'status' => Call::STATUS_ENDED,
                'ended_at' => $endedAt,
                'end_reason' => $isAnswered && in_array($reason, [Call::END_REASON_CALLER_CANCELLED, Call::END_REASON_TIMEOUT], true)
                    ? Call::END_REASON_COMPLETED
                    : $reason,
            ]);

            $lockedCall->participants()
                ->whereNull('left_at')
                ->update(['left_at' => $endedAt]);

            return Message::query()->firstOrCreate(
                ['call_id' => $lockedCall->id],
                [
                    'thread_id' => $lockedCall->thread_id,
                    'user_id' => $lockedCall->initiated_by,
                    'type' => Message::TYPE_CALL,
                    'body' => null,
                    'call_duration_seconds' => $connectedAt === null
                        ? 0
                        : (int) $connectedAt->diffInSeconds($endedAt),
                ],
            );
        });

        if ($message === null) {
            return false;
        }

        if ($notify) {
            $this->announce($call->refresh(), $message);
        }

        return true;
    }

    /** Each channel is isolated so that one failing does not silence the others. */
    private function announce(Call $call, Message $message): void
    {
        $call->load([
            'initiator:id,name,avatar',
            'invites.user:id,name,avatar',
            'participants.user:id,name,avatar',
        ]);

        rescue(fn () => CallUpdated::dispatch((new CallResource($call))->toArray(request())));
        rescue(fn () => $this->sendCallEndedPushes($call));
        rescue(function () use ($call, $message): void {
            $message->load(['user', 'call']);
            SendMessageJob::dispatch(ChatMessagePayload::forDispatch($message, $call->initiator));
        });
    }

    /**
     * The initiator gets no VoIP push: iOS requires every VoIP push to be reported to
     * CallKit, and their device has no incoming call to report it against.
     */
    private function sendCallEndedPushes(Call $call): void
    {
        $data = [
            'type' => 'call_ended',
            'call_id' => $call->uuid,
            'callkit_uuid' => (string) $call->callkit_uuid,
            'thread_id' => (string) $call->thread_id,
            'end_reason' => (string) $call->end_reason,
            'ended_at' => $call->ended_at->toIso8601String(),
            'reason' => 'remote_ended',
        ];

        User::query()
            ->whereIn('id', $call->invites->pluck('user_id')->push($call->initiated_by))
            ->with('pushDevices')
            ->get()
            ->each(function (User $user) use ($call, $data): void {
                foreach ($user->pushDevices as $pushDevice) {
                    if ($pushDevice->platform === PushDevice::PLATFORM_ANDROID && $pushDevice->fcm_token !== null) {
                        $this->fcmService->sendCallEndedToAndroid($pushDevice->fcm_token, $call->uuid, $data);

                        continue;
                    }

                    if (
                        $pushDevice->platform === PushDevice::PLATFORM_IOS
                        && $pushDevice->voip_token !== null
                        && (int) $user->id !== (int) $call->initiated_by
                        && $this->apnsVoipService->isConfigured()
                    ) {
                        SendApnsVoipNotification::dispatch(
                            $pushDevice->id,
                            $call->uuid,
                            ['aps' => ['content-available' => 1], ...$data],
                        );
                    }
                }
            });
    }
}
