<?php

namespace App\Console\Commands;

use App\Features\Priv8Tickets\Actions\ReleaseStaleTicketOrders;
use Illuminate\Console\Command;

/**
 * priv8: 決済待ちのまま残ったチケットの注文を片付け、押さえた在庫を戻す（App\Features\Priv8Tickets\Actions\ReleaseStaleTicketOrders）。
 * 5分おきに routes/console.php が走らせる。
 */
class Priv8TicketsReleaseStaleCommand extends Command
{
    protected $signature = 'priv8:tickets-release-stale';

    protected $description = 'priv8: 決済待ちのまま残ったチケットの注文を片付け、押さえた在庫を戻す';

    public function handle(ReleaseStaleTicketOrders $release): int
    {
        if (! config('priv8.tickets')) {
            $this->info('チケットが切られているので、何もしない');

            return self::SUCCESS;
        }
        $r = $release();
        $this->info("取り消し {$r['released']} 件・確定 {$r['settled']} 件・次の回に問い合わせ {$r['deferred']} 件");

        return self::SUCCESS;
    }
}
