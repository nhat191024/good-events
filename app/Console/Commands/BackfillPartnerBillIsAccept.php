<?php

namespace App\Console\Commands;

use App\Enum\PartnerBillStatus;
use App\Models\PartnerBill;
use Illuminate\Console\Command;

class BackfillPartnerBillIsAccept extends Command
{
    protected $signature = 'partner-bills:backfill-is-accept
                            {--dry-run : Report matching bills without updating them}';

    protected $description = 'Set is_accept = true for partner bills that are in_job or completed';

    public function handle(): int
    {
        $query = PartnerBill::query()
            ->whereIn('status', [PartnerBillStatus::IN_JOB, PartnerBillStatus::COMPLETED])
            ->where('is_accept', false);

        if ($this->option('dry-run')) {
            $this->info("Would accept {$query->count()} partner bill(s).");

            return self::SUCCESS;
        }

        $updated = $query->toBase()->update(['is_accept' => true]);

        $this->info("Accepted {$updated} partner bill(s).");

        return self::SUCCESS;
    }
}
