<?php

namespace App\Console\Commands;

use App\Models\Call;
use App\Services\CallEndService;
use Illuminate\Console\Command;

class ExpireCalls extends Command
{
    /** @var string */
    protected $signature = 'calls:expire';

    /** @var string */
    protected $description = 'Kết thúc cuộc gọi quá hạn đổ chuông hoặc quá thời lượng tối đa';

    public function handle(CallEndService $callEndService): int
    {
        Call::query()
            ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
            ->where('expires_at', '<=', now())
            ->eachById(function (Call $call) use ($callEndService): void {
                rescue(fn () => $callEndService->end($call, Call::END_REASON_TIMEOUT));
            });

        return self::SUCCESS;
    }
}
