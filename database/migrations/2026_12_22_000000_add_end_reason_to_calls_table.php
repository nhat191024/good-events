<?php

use App\Models\Call;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->string('end_reason', 32)->nullable()->after('status');
        });

        $this->closeStaleCalls();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn('end_reason');
        });
    }

    /**
     * Close calls that already expired without sending notifications,
     * so the first `calls:expire` run does not flood old threads.
     */
    private function closeStaleCalls(): void
    {
        DB::table('calls')
            ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(500, function ($calls): void {
                $callIds = $calls->pluck('id');

                DB::table('call_participants')
                    ->whereIn('call_id', $callIds)
                    ->whereNull('left_at')
                    ->update(['left_at' => now(), 'updated_at' => now()]);

                DB::table('calls')
                    ->whereIn('id', $callIds)
                    ->update([
                        'status' => Call::STATUS_ENDED,
                        'end_reason' => Call::END_REASON_TIMEOUT,
                        'ended_at' => DB::raw('expires_at'),
                        'updated_at' => now(),
                    ]);
            });
    }
};
