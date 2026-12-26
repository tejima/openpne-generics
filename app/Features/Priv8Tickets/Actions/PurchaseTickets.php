<?php

namespace App\Features\Priv8Tickets\Actions;

use App\Features\Priv8Tickets\Payjp;
use App\Features\Priv8Tickets\Ticket;
use App\Features\Priv8Tickets\TicketEvent;
use App\Features\Priv8Tickets\TicketMail;
use App\Features\Priv8Tickets\TicketOrder;
use App\Features\Priv8Tickets\TicketType;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: チケットを買う。
 *
 * 1. 券種を lockForUpdate で押さえ、期限・売り切れ・一人の上限を確かめて、注文（pending）と
 *    チケット（reserved）を作る。ここで在庫を押さえるので、決済のあいだに売り過ぎない
 * 2. 合計が 0 円ならそのまま確定。そうでなければロックを外してから Pay.jp で支払いを作る
 * 3. 成功なら paid / valid、失敗なら failed / canceled（在庫を戻す）
 */
class PurchaseTickets
{
    public function __construct(private Payjp $payjp) {}

    /**
     * @param  array<int, int>  $quantities  券種の id => 枚数
     * @param  list<string>  $attendeeNames  入場券の一枚ずつの名前（並びは券種の並び順）
     * @param  array{name: string, email: string|null, agreed: list<string>}  $details
     */
    public function __invoke(TicketEvent $event, Member $member, array $quantities, array $attendeeNames, array $details, ?string $token): TicketOrder
    {
        $quantities = array_filter(array_map('intval', $quantities), fn (int $q) => $q > 0);
        if ($quantities === []) {
            throw ValidationException::withMessages(['quantities' => '枚数を選んでください']);
        }

        $order = DB::transaction(function () use ($event, $member, $quantities, $attendeeNames, $details) {
            $now = Carbon::now();
            /** @var Collection<int, TicketType> $types */
            $types = TicketType::query()->where('event_id', $event->id)->whereIn('id', array_keys($quantities))
                ->orderBy('sort')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($types->count() !== count($quantities)) {
                throw ValidationException::withMessages(['quantities' => '選べない券種が入っています']);
            }

            $held = Ticket::query()->where('event_id', $event->id)->where('member_id', $member->getKey())->whereIn('status', Ticket::HOLDING);
            $already = (clone $held)->count();
            $total = array_sum($quantities);
            if ($already + $total > $event->max_per_member) {
                $left = max(0, $event->max_per_member - $already);
                throw ValidationException::withMessages(['quantities' => "このイベントのチケットは一人 {$event->max_per_member} 枚までです（あと {$left} 枚）"]);
            }
            $hasAdmission = (clone $held)->whereHas('type', fn ($q) => $q->where('admission', true))->exists();

            $amount = 0;
            $wantsAdmission = false;
            foreach ($types as $type) {
                $qty = $quantities[$type->id];
                if ($type->hidden) {
                    throw ValidationException::withMessages(['quantities' => '選べない券種が入っています']);
                }
                $state = $type->saleState(null, $now);
                if ($state !== TicketType::SALE_ON) {
                    throw ValidationException::withMessages(['quantities' => match ($state) {
                        TicketType::SALE_NOT_YET => "「{$type->name}」はまだ販売していません",
                        TicketType::SALE_ENDED => "「{$type->name}」の販売は終わりました",
                        default => "「{$type->name}」は売り切れました",
                    }]);
                }
                $remaining = $type->remaining();
                if ($remaining !== null && $qty > $remaining) {
                    throw ValidationException::withMessages(['quantities' => "「{$type->name}」は残り {$remaining} 枚です"]);
                }
                if ($type->max_per_order !== null && $qty > $type->max_per_order) {
                    throw ValidationException::withMessages(['quantities' => "「{$type->name}」は一度に {$type->max_per_order} 枚までです"]);
                }
                $amount += $type->price * $qty;
                $wantsAdmission = $wantsAdmission || $type->admission;
            }
            if (! $hasAdmission && ! $wantsAdmission) {
                throw ValidationException::withMessages(['quantities' => '駐車券などは、入場券と一緒に（または入場券を持っている人が）買ってください']);
            }

            $order = TicketOrder::query()->create([
                'event_id' => $event->id,
                'member_id' => $member->getKey(),
                'status' => TicketOrder::STATUS_PENDING,
                'amount' => $amount,
                'details' => $details,
            ]);
            $i = 0;
            foreach ($types as $type) {
                for ($n = 0; $n < $quantities[$type->id]; $n++) {
                    $name = $type->admission ? Str::trim((string) ($attendeeNames[$i++] ?? '')) : '';
                    Ticket::query()->create([
                        'order_id' => $order->id,
                        'event_id' => $event->id,
                        'ticket_type_id' => $type->id,
                        'member_id' => $member->getKey(),
                        'code' => Ticket::newCode(),
                        'attendee_name' => $name !== '' ? mb_substr($name, 0, 100) : ($type->admission ? $details['name'] : null),
                        'price' => $type->price,
                        'status' => Ticket::STATUS_RESERVED,
                    ]);
                }
            }

            return $order;
        });

        if ($order->amount === 0) {
            return $this->settle($order, null);
        }

        if (! Payjp::enabled() || $token === null || $token === '') {
            $this->fail($order, Payjp::enabled() ? 'カードの情報がありません' : (string) Payjp::disabledReason());
            throw ValidationException::withMessages(['card' => Payjp::enabled() ? 'カードの情報を入れてください' : (string) Payjp::disabledReason()]);
        }

        // 頼んだことを先に残す（ここで落ちても、後始末が Pay.jp に問い合わせて確かめられるように）
        $order->update(['charge_attempted_at' => Carbon::now()]);
        $result = $this->payjp->charge(
            $order->amount,
            $token,
            "priv8-ticket-order-{$order->id}",
            "{$event->title} チケット（注文 {$order->id}）",
            ['order_id' => $order->id, 'member_id' => $member->getKey(), 'event_id' => $event->id],
        );

        return $this->apply($order, $result);
    }

    /**
     * 3D セキュアの本人認証のあと（画面が認証のウィンドウを閉じたら呼ぶ）。やめたなら取り消して在庫を戻し、
     * 終えたなら Pay.jp で支払いを仕上げる。もう決済待ちでなければ（後始末が取り消した・二度押し）何もしない。
     */
    public function finishThreeDSecure(TicketOrder $order, bool $canceled): TicketOrder
    {
        if ($order->status !== TicketOrder::STATUS_PENDING || $order->payjp_charge_id === null) {
            return $order;
        }
        if ($canceled) {
            $this->fail($order, '本人認証（3D セキュア）をやめたので取り消しました');
            throw ValidationException::withMessages(['card' => '本人認証（3D セキュア）が終わらなかったので、購入を取り消しました。もう一度お試しください']);
        }

        return $this->apply($order, $this->payjp->tdsFinish($order->payjp_charge_id));
    }

    /** @param  array{status: string, id?: string, message?: string}  $result */
    private function apply(TicketOrder $order, array $result): TicketOrder
    {
        if ($result['status'] === 'tds') {
            // 本人認証を待つ。在庫は押さえたまま（終わらなければ後始末が戻す）
            $order->update(['payjp_charge_id' => $result['id'] ?? null]);

            return $order->refresh();
        }
        if ($result['status'] !== 'paid') {
            $this->fail($order, (string) ($result['message'] ?? ''));
            throw ValidationException::withMessages(['card' => (string) ($result['message'] ?? 'カードの決済ができませんでした')]);
        }

        return $this->settle($order, $result['id'] ?? null);
    }

    /** 支払いができた注文を確定し、確認のメールを送る（後始末の ReleaseStaleTicketOrders からも呼ぶ）。 */
    public function settle(TicketOrder $order, ?string $chargeId): TicketOrder
    {
        $settled = DB::transaction(function () use ($order, $chargeId) {
            // 後始末と購入が同時に確定させても、一度だけ
            $updated = TicketOrder::query()->whereKey($order->id)->where('status', TicketOrder::STATUS_PENDING)
                ->update(['status' => TicketOrder::STATUS_PAID, 'payjp_charge_id' => $chargeId, 'paid_at' => Carbon::now()]);
            if ($updated === 0) {
                return false;
            }
            $order->tickets()->update(['status' => Ticket::STATUS_VALID]);

            return true;
        });
        $order->refresh();
        if ($settled) {
            TicketMail::send($order);
        }

        return $order;
    }

    /** 注文を取り消し、押さえた在庫を戻す（まだ決済待ちのときだけ）。 */
    public function fail(TicketOrder $order, string $message): void
    {
        DB::transaction(function () use ($order, $message) {
            $updated = TicketOrder::query()->whereKey($order->id)->where('status', TicketOrder::STATUS_PENDING)
                ->update(['status' => TicketOrder::STATUS_FAILED, 'failure' => mb_substr($message, 0, 200)]);
            if ($updated > 0) {
                $order->tickets()->update(['status' => Ticket::STATUS_CANCELED]);
            }
        });
        $order->refresh();
    }
}
