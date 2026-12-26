<?php

namespace App\Features\Priv8Tickets\Actions;

use App\Features\Priv8Tickets\Payjp;
use App\Features\Priv8Tickets\Ticket;
use App\Features\Priv8Tickets\TicketNotices;
use App\Features\Priv8Tickets\TicketOrder;
use App\Features\Priv8Tickets\TicketTransfer;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * priv8: 管理者が注文を取り消して払い戻す（注文の全額。チケットを一枚ずつ戻すのはまだ）。
 *
 * - 支払い済みの注文だけ。入場済みのチケットを含む注文は払い戻さない
 * - 有料なら先に Pay.jp で払い戻し（Refund）、できたら注文を refunded、チケットを canceled（在庫が戻る）、
 *   待っている譲渡の申し出を取り消す。譲渡されたチケットも使えなくなる（お金は払った人に戻る）
 * - 買った人（と連絡先のメール）に知らせる
 */
class RefundTicketOrder
{
    public function __construct(private Payjp $payjp) {}

    public function __invoke(TicketOrder $order, Member $actor, string $reason): TicketOrder
    {
        if ($order->status !== TicketOrder::STATUS_PAID) {
            throw ValidationException::withMessages(['refund' => '支払い済みの注文だけ払い戻せます']);
        }
        if ($order->tickets()->whereNotNull('checked_in_at')->exists()) {
            throw ValidationException::withMessages(['refund' => '入場済みのチケットがある注文は払い戻せません']);
        }
        if ($order->amount > 0) {
            if ($order->payjp_charge_id === null || ! Payjp::enabled()) {
                throw ValidationException::withMessages(['refund' => (string) (Payjp::disabledReason() ?? '支払いの記録が無いので、Pay.jp で払い戻せません')]);
            }
            $result = $this->payjp->refund($order->payjp_charge_id, $reason !== '' ? $reason : "注文 {$order->id} の取り消し");
            if (! $result['ok']) {
                throw ValidationException::withMessages(['refund' => (string) $result['message']]);
            }
        }

        DB::transaction(function () use ($order, $actor, $reason) {
            $order->update([
                'status' => TicketOrder::STATUS_REFUNDED,
                'refunded_at' => Carbon::now(),
                'refunded_by' => $actor->getKey(),
                'refund_reason' => $reason !== '' ? mb_substr($reason, 0, 200) : null,
            ]);
            $ids = $order->tickets()->pluck('id');
            Ticket::query()->whereIn('id', $ids)->update(['status' => Ticket::STATUS_CANCELED]);
            TicketTransfer::query()->whereIn('ticket_id', $ids)->where('status', TicketTransfer::STATUS_PENDING)
                ->update(['status' => TicketTransfer::STATUS_CANCELED, 'responded_at' => Carbon::now()]);
        });
        $order->refresh();
        TicketNotices::refunded($order);

        return $order;
    }
}
