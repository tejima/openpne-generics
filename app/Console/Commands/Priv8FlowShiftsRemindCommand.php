<?php

namespace App\Console\Commands;

use App\Features\Priv8Flow\FlowShiftReminders;
use App\Features\Priv8Flow\FlowShifts;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * priv8: 当番の前日の催促（App\Features\Priv8Flow\FlowShiftReminders、flow-shifts）。毎時 routes/console.php が走らせる。
 */
class Priv8FlowShiftsRemindCommand extends Command
{
    protected $signature = 'priv8:flow-shifts-remind';

    protected $description = 'priv8: 明日の当番を、確定した人と（足りなければ）世話役に知らせる';

    public function handle(): int
    {
        if (! FlowShifts::enabled()) {
            $this->info('当番が切られているので、何もしない');

            return self::SUCCESS;
        }
        $this->info('催促: '.FlowShiftReminders::run(CarbonImmutable::now()).' 件');

        return self::SUCCESS;
    }
}
