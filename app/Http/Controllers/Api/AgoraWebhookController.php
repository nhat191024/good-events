<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\HandleAgoraUserLeft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Receives Agora Notifications (NCS) channel events for the RTC communication profile.
 */
class AgoraWebhookController extends Controller
{
    private const int EVENT_USER_JOINED = 107;

    private const int EVENT_USER_LEFT = 108;

    private const int REASON_QUIT = 1;

    private const int REASON_JOINED_FROM_NEW_DEVICE = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('services.agora.ncs_secret');

        abort_if($secret === '', 503, 'Agora webhook is not configured.');
        abort_unless($this->hasValidSignature($request, $secret), 401, 'Invalid signature.');

        $eventType = $request->integer('eventType');
        $channel = (string) $request->input('payload.channelName');
        $userId = $request->integer('payload.uid');

        if (in_array($eventType, [self::EVENT_USER_JOINED, self::EVENT_USER_LEFT], true) && $channel !== '' && $userId > 0) {
            $this->handleUserEvent($eventType, $channel, $userId, $request);
        }

        return response()->json(['success' => true]);
    }

    private function handleUserEvent(int $eventType, string $channel, int $userId, Request $request): void
    {
        $sequence = $request->integer('payload.clientSeq');

        if (! $this->recordSequence($channel, $userId, $sequence) || $eventType !== self::EVENT_USER_LEFT) {
            return;
        }

        $reason = $request->integer('payload.reason');

        if ($reason === self::REASON_JOINED_FROM_NEW_DEVICE) {
            return;
        }

        HandleAgoraUserLeft::dispatch($channel, $userId, $sequence)
            ->delay(now()->addSeconds($reason === self::REASON_QUIT ? 3 : 8));
    }

    /** Agora may deliver events out of order, so only the newest one per user counts. */
    private function recordSequence(string $channel, int $userId, int $sequence): bool
    {
        $key = HandleAgoraUserLeft::sequenceKey($channel, $userId);

        return Cache::lock("{$key}:lock", 5)->block(3, function () use ($key, $sequence): bool {
            if ($sequence < (int) Cache::get($key, 0)) {
                return false;
            }

            Cache::put($key, $sequence, now()->addDay());

            return true;
        });
    }

    private function hasValidSignature(Request $request, string $secret): bool
    {
        $body = $request->getContent();

        return hash_equals(hash_hmac('sha256', $body, $secret), (string) $request->header('Agora-Signature-V2'))
            || hash_equals(hash_hmac('sha1', $body, $secret), (string) $request->header('Agora-Signature'));
    }
}
