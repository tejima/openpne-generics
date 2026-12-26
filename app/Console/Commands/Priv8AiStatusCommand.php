<?php

namespace App\Console\Commands;

use App\Features\Priv8House\HouseHealth;
use Illuminate\Console\Command;

/** priv8: 定期実行の bot の調子を見て、「AI 正常」🟢 と「AI トラブル」⚠️ のグループに入れ替える（App\Features\Priv8House\HouseHealth、name-signs） */
class Priv8AiStatusCommand extends Command
{
    protected $signature = 'priv8:ai-status';

    protected $description = 'priv8: 定期実行の bot の調子を見て、正常・トラブルのグループに入れ替える';

    public function handle(HouseHealth $health): int
    {
        $this->info(HouseHealth::enabled() ? $health->sync().' 件入れ替えた' : '設定が切られているので、何もしない');

        return self::SUCCESS;
    }
}
