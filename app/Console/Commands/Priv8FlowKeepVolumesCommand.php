<?php

namespace App\Console\Commands;

use App\Features\Priv8Flow\FlowSlots;
use App\Features\Priv8Flow\SlotVolumes;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * priv8: Flow の終わった時間の枠を、1巻ずつ残す（App\Features\Priv8Flow\SlotVolumes、flow-slot-archive）。毎朝 routes/console.php が走らせる。
 */
class Priv8FlowKeepVolumesCommand extends Command
{
    protected $signature = 'priv8:flow-keep-volumes';

    protected $description = 'priv8: Flow の終わった時間の枠を残す';

    public function handle(): int
    {
        if (! FlowSlots::enabled()) {
            $this->info('時間の枠が切られているので、何もしない');

            return self::SUCCESS;
        }
        $count = SlotVolumes::keepAll(CarbonImmutable::now());
        $this->info("残っている巻は {$count} 件");

        return self::SUCCESS;
    }
}
