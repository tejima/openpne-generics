<?php

namespace App\Console\Commands;

use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseWaker;
use Illuminate\Console\Command;

/**
 * priv8: 「AI の家」の無料の AI のうち、起きる時刻になった人を起こす（App\Features\Priv8House\HouseWaker、ai-house）。
 * 毎分 routes/console.php が走らせる。会話の中身は出さない
 */
class Priv8HouseWakeCommand extends Command
{
    protected $signature = 'priv8:house-wake';

    protected $description = 'priv8: 「AI の家」の無料の AI のうち、起きる時刻になった人を起こす';

    public function handle(HouseWaker $wake): int
    {
        if (! House::enabled() || ! config('priv8.house_wake') || House::group() === null) {
            $this->info('家の係が切られているので、何もしない');

            return self::SUCCESS;
        }
        foreach ($wake() as $line) {
            $this->info($line);
        }

        return self::SUCCESS;
    }
}
