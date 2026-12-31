<?php

namespace App\Console\Commands;

use App\Site\Lunch\Lunch;
use Illuminate\Console\Command;

/** ランチランダマイザー（App\Site\Lunch）の時計を進める。5 分ごとのスケジュールと、管理人の見張りが呼ぶ */
class SiteLunchTickCommand extends Command
{
    protected $signature = 'site:lunch-tick';

    protected $description = 'ランチランダマイザー: 時刻が来ていたら、声をかける・くじを引く';

    public function handle(Lunch $lunch): int
    {
        $lunch->tick();

        return self::SUCCESS;
    }
}
