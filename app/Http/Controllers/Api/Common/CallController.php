<?php

namespace App\Http\Controllers\Api\Common;

use App\Events\CallUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\AccessThreadCallRequest;
use App\Http\Requests\StartCallRequest;
use App\Http\Resources\Api\CallResource;
use App\Jobs\SendApnsVoipNotification;
use App\Models\Call;
use App\Models\PushDevice;
use App\Models\Thread;
use App\Models\User;
use App\Services\AgoraTokenService;
use App\Services\ApnsVoipService;
use App\Services\CallEndService;
use App\Services\FCMService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class CallController extends Controller
{
    public function __construct(
        private readonly AgoraTokenService $agoraTokenService,
        private readonly ApnsVoipService $apnsVoipService,
        private readonly FCMService $fcmService,
        private readonly CallEndService $callEndService,
    ) {}

    public function store(StartCallRequest $request, int $thread): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();
        $ringTtl = max(15, (int) config('services.agora.ring_ttl', 45));

        $call = DB::transaction(function () use ($thread, $user, $validated, $ringTtl): ?Call {
            Thread::query()->lockForUpdate()->findOrFail($thread);

            if (Call::query()->active()->where('thread_id', $thread)->exists()) {
                return null;
            }

            $uuid = (string) Str::ulid();
            $call = Call::query()->create([
                'uuid' => $uuid,
                'callkit_uuid' => (string) Str::uuid(),
                'thread_id' => $thread,
                'initiated_by' => $user->id,
                'channel' => "call_{$uuid}",
                'type' => $validated['type'],
                'status' => Call::STATUS_RINGING,
                'started_at' => now(),
                'expires_at' => now()->addSeconds($ringTtl),
            ]);

            $call->invites()->createMany(
                collect($validated['invited_user_ids'])
                    ->map(fn (int $userId): array => ['user_id' => $userId])
                    ->all()
            );

            $call->participants()->create([
                'user_id' => $user->id,
                'joined_at' => now(),
            ]);

            return $call;
        });

        if ($call === null) {
            return response()->json([
                'message' => 'Cuộc trò chuyện này đang có một cuộc gọi khác.',
            ], 409);
        }

        $call = $this->loadCall($call);
        $payload = $this->callPayload($call, $request);

        CallUpdated::dispatch($payload);
        $this->notifyInvitedUsers($call, $user);

        return response()->json([
            'call' => $payload,
            'credentials' => $this->agoraTokenService->generateRtcToken(
                $call->channel,
                (int) $user->id,
            ),
        ], 201);
    }

    public function active(AccessThreadCallRequest $request, int $thread): JsonResponse
    {
        $call = Call::query()
            ->active()
            ->where('thread_id', $thread)
            ->latest('id')
            ->first();

        return response()->json([
            'call' => $call === null
                ? null
                : $this->callPayload($this->loadCall($call), $request),
        ]);
    }

    public function join(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('join', $call);

        DB::transaction(function () use ($call, $request): void {
            $lockedCall = Call::query()->lockForUpdate()->findOrFail($call->id);
            $this->abortIfNotActive($lockedCall);

            $lockedCall->participants()->updateOrCreate(
                ['user_id' => $request->user()->id],
                ['joined_at' => now(), 'left_at' => null],
            );

            $lockedCall->invites()
                ->where('user_id', $request->user()->id)
                ->where('status', 'pending')
                ->update(['status' => 'accepted', 'responded_at' => now()]);

            if (
                $lockedCall->status === Call::STATUS_RINGING
                && (int) $lockedCall->initiated_by !== (int) $request->user()->id
            ) {
                $lockedCall->update([
                    'status' => Call::STATUS_ACTIVE,
                    'expires_at' => now()->addSeconds(max(60, (int) config('services.agora.call_ttl', 14400))),
                ]);
            }
        });

        $call = $this->loadCall($call->refresh());
        $payload = $this->callPayload($call, $request);
        CallUpdated::dispatch($payload);

        return response()->json([
            'call' => $payload,
            'credentials' => $this->agoraTokenService->generateRtcToken(
                $call->channel,
                (int) $request->user()->id,
            ),
        ]);
    }

    public function leave(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('view', $call);
        $this->abortIfNotActive($call);

        $hasLeft = $call->participants()
            ->where('user_id', $request->user()->id)
            ->whereNull('left_at')
            ->update(['left_at' => now()]) > 0;

        $endReason = $hasLeft ? $this->endReasonAfterLeaving($call->refresh(), $request->user()) : null;

        if ($endReason === null || ! $this->callEndService->end($call, $endReason)) {
            $this->broadcastCall($call, $request);
        }

        return response()->json(['success' => true]);
    }

    public function decline(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('view', $call);
        $this->abortIfNotActive($call);

        $updated = $call->invites()
            ->where('user_id', $request->user()->id)
            ->where('status', 'pending')
            ->update(['status' => 'declined', 'responded_at' => now()]);

        if ($updated === 0) {
            return response()->json([
                'message' => 'Bạn không có lời mời cuộc gọi đang chờ.',
            ], 409);
        }

        $shouldEndCall = ! $call->invites()
            ->where('status', 'pending')
            ->exists()
            && ! $call->participants()
                ->where('user_id', '!=', $call->initiated_by)
                ->whereNull('left_at')
                ->exists();

        $hasEnded = $shouldEndCall && $this->callEndService->end($call, Call::END_REASON_DECLINED);

        if (! $hasEnded) {
            $this->broadcastCall($call, $request);
        }

        return response()->json([
            'success' => true,
            'call_ended' => $hasEnded,
        ]);
    }

    public function end(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('end', $call);
        $this->abortIfNotActive($call);

        if (! $this->callEndService->end($call, Call::END_REASON_CALLER_CANCELLED)) {
            abort(409, 'Cuộc gọi đã kết thúc.');
        }

        return response()->json(['success' => true]);
    }

    private function abortIfNotActive(Call $call): void
    {
        abort_unless($call->isActive(), 409, 'Cuộc gọi đã kết thúc.');
    }

    private function endReasonAfterLeaving(Call $call, User $user): ?string
    {
        if ($call->status === Call::STATUS_RINGING) {
            return (int) $call->initiated_by === (int) $user->id
                ? Call::END_REASON_CALLER_CANCELLED
                : null;
        }

        return $call->participants()->whereNull('left_at')->count() <= 1
            ? Call::END_REASON_COMPLETED
            : null;
    }

    private function broadcastCall(Call $call, Request $request): void
    {
        CallUpdated::dispatch($this->callPayload($this->loadCall($call->refresh()), $request));
    }

    private function loadCall(Call $call): Call
    {
        return $call->load([
            'initiator:id,name,avatar',
            'invites.user:id,name,avatar',
            'participants.user:id,name,avatar',
        ]);
    }

    /** @return array<string, mixed> */
    private function callPayload(Call $call, Request $request): array
    {
        return (new CallResource($call))->toArray($request);
    }

    private function notifyInvitedUsers(Call $call, User $initiator): void
    {
        $invitedUsers = User::query()
            ->whereIn('id', $call->invites->pluck('user_id'))
            ->with('pushDevices')
            ->get();

        foreach ($invitedUsers as $invitedUser) {
            $notificationData = [
                'type' => 'incoming_call',
                'call_id' => $call->uuid,
                'callkit_uuid' => $call->callkit_uuid,
                'thread_id' => (string) $call->thread_id,
                'call_type' => $call->type,
                'initiator_id' => (string) $initiator->id,
                'initiator_name' => $initiator->name,
                'expires_at' => $call->expires_at->toIso8601String(),
            ];
            $sent = false;

            foreach ($invitedUser->pushDevices as $pushDevice) {
                $canSendVoip = $pushDevice->platform === PushDevice::PLATFORM_IOS
                    && $pushDevice->voip_token !== null
                    && $this->apnsVoipService->isConfigured();

                if ($canSendVoip) {
                    SendApnsVoipNotification::dispatch(
                        $pushDevice->id,
                        $call->uuid,
                        [
                            'aps' => ['content-available' => 1],
                            ...$notificationData,
                            'caller_name' => $initiator->name,
                            'handle' => (string) $initiator->id,
                            'has_video' => $call->type === Call::TYPE_VIDEO,
                        ],
                    );
                    $sent = true;

                    continue;
                }

                if ($pushDevice->fcm_token !== null) {
                    if ($pushDevice->platform === PushDevice::PLATFORM_ANDROID) {
                        $this->fcmService->sendIncomingCallToAndroid(
                            $pushDevice->fcm_token,
                            $call->uuid,
                            $notificationData,
                        );
                    } else {
                        $this->fcmService->sendToToken(
                            $pushDevice->fcm_token,
                            'Cuộc gọi đến',
                            "{$initiator->name} đang mời bạn tham gia cuộc gọi.",
                            $notificationData,
                            '10',
                        );
                    }
                    $sent = true;
                }
            }

            if (! $sent) {
                $sent = $this->fcmService->sendToUser(
                    $invitedUser,
                    'Cuộc gọi đến',
                    "{$initiator->name} đang mời bạn tham gia cuộc gọi.",
                    $notificationData,
                    '10',
                );
            }

            if ($sent) {
                $call->invites()
                    ->where('user_id', $invitedUser->id)
                    ->update(['notified_at' => now()]);
            }
        }
    }
}
