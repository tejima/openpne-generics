<?php

namespace App\Console\Commands;

use App\Features\Priv8Lunch\Lunch;
use Illuminate\Console\Command;

/** ランチランダマイザー（App\Features\Priv8Lunch）の時計を進める。5 分ごとのスケジュールと、管理人の見張りが呼ぶ */
class Priv8LunchTickCommand extends Command
{
    protected $signature = 'priv8:lunch-tick';

    protected $description = 'ランチランダマイザー: 時刻が来ていたら、声をかける・くじを引く';

    public function handle(Lunch $lunch): int
    {
        $lunch->tick();

        return self::SUCCESS;
    }
}
