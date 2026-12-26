<?php

namespace App\Features\Priv8Tickets\Actions;

use App\Features\Priv8Tickets\Payjp;
use App\Features\Priv8Tickets\TicketOrder;
use Illuminate\Support\Carbon;

/**
 * priv8: 決済待ち（pending）のまま残った注文の後始末。購入の途中でサーバーが落ちたり、画面を閉じたりして
 * PurchaseTickets が最後まで行かなかった注文を、config('priv8.payjp.stale_minutes') 分たったら片付ける。
 *
 * - Pay.jp に支払いを頼む前に止まった注文（charge_attempted_at が空）: 支払いは無いので、取り消して在庫を戻す
 * - 頼んだあとに止まった注文: Pay.jp に問い合わせ、支払いができていれば確定（チケットを有効にし、確認メールを送る）、
 *   無ければ取り消す。問い合わせられなかったら、次の回にもう一度問い合わせる（在庫は押さえたまま）
 *
 * 5分おきに priv8:tickets-release-stale が走らせる。
 */
class ReleaseStaleTicketOrders
{
    public function __construct(private Payjp $payjp, private PurchaseTickets $purchase) {}

    /** @return array{released: int, settled: int, deferred: int} */
    public function __invoke(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $before = $now->copy()->subMinutes(max(1, (int) config('priv8.payjp.stale_minutes', 30)));
        $result = ['released' => 0, 'settled' => 0, 'deferred' => 0];

        TicketOrder::query()->where('status', TicketOrder::STATUS_PENDING)->where('created_at', '<', $before)
            ->orderBy('id')->limit(200)->get()
            ->each(function (TicketOrder $order) use (&$result) {
                if ($order->charge_attempted_at === null) {
                    $this->purchase->fail($order, '決済の前に止まったので取り消しました');
                    $result['released']++;

                    return;
                }
                $chargeId = $this->payjp->findPaidCharge((int) $order->id, $order->charge_attempted_at);
                if ($chargeId === null) {
                    $result['deferred']++;
                } elseif ($chargeId === '') {
                    $this->purchase->fail($order, '決済が確かめられなかったので取り消しました');
                    $result['released']++;
                } else {
                    $this->purchase->settle($order, $chargeId);
                    $result['settled']++;
                }
            });

        return $result;
    }
}
