<?php

namespace App\Console\Commands;

use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Console\Command;

class ReleaseSellerSettlements extends Command
{
    protected $signature = 'settlements:release';

    protected $description = 'Record paid order entitlements and release eligible seller balances.';

    public function handle(SettlementService $settlements): int
    {
        $count = $settlements->synchronizeAndRelease();
        $this->info("Processed {$count} settlement ledger actions.");

        return self::SUCCESS;
    }
}
