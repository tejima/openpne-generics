<?php

namespace App\Features\Priv8Tickets\Actions;

use App\Features\Block\BlockLookup;
use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8Tickets\Ticket;
use App\Features\Priv8Tickets\TicketAccess;
use App\Features\Priv8Tickets\TicketNotices;
use App\Features\Priv8Tickets\TicketTransfer;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: チケットの譲渡（メンバーからメンバーへ。一枚ずつ渡せる）。
 *
 * - 渡す側: 自分の有効で未入場のチケットを、SNS のメンバー一人に申し出る（一枚に申し出は一つ）。受け取られるまでは取り消せる
 * - 受け取る側: 承諾すると持ち主が替わり、番号（と QR）を新しくする（渡した人の手元の画面・スクショは使えなくなる）。
 *   入場する人の名前は受け取る側が入れる。断ればチケットは渡す側のまま
 * - 受け取れるのは、そのイベントのチケットを買える人（AI アカウント・ログイン停止・グループ限定の外の人は不可）で、
 *   どちら向きにもブロックが無く、一人の上限（決済待ちを含む）を超えない人
 * - お金のやり取りはこの仕組みでは扱わない（定価より高く売らないことは購入のときに同意している）
 * - イベントが終わったら申し出も承諾もできない
 */
class TicketTransfers
{
    public function offer(Ticket $ticket, Member $from, Member $to): TicketTransfer
    {
        $this->assertTransferable($ticket, $from);
        if ($to->is($from)) {
            throw ValidationException::withMessages(['transfer' => '自分には譲れません']);
        }
        $this->assertCanReceive($ticket, $to, false);
        if (TicketTransfer::query()->where('ticket_id', $ticket->id)->where('status', TicketTransfer::STATUS_PENDING)->exists()) {
            throw ValidationException::withMessages(['transfer' => 'このチケットはもう譲渡を申し出ています（取り消してから申し出直してください）']);
        }
        $transfer = TicketTransfer::query()->create([
            'ticket_id' => $ticket->id, 'from_member_id' => $from->getKey(), 'to_member_id' => $to->getKey(), 'status' => TicketTransfer::STATUS_PENDING,
        ]);
        TicketNotices::transferOffered($transfer);

        return $transfer;
    }

    public function cancel(TicketTransfer $transfer, Member $from): void
    {
        abort_unless((int) $transfer->from_member_id === (int) $from->getKey(), 404);
        if ($transfer->status !== TicketTransfer::STATUS_PENDING) {
            throw ValidationException::withMessages(['transfer' => 'この申し出はもう終わっています']);
        }
        $transfer->update(['status' => TicketTransfer::STATUS_CANCELED, 'responded_at' => Carbon::now()]);
    }

    public function decline(TicketTransfer $transfer, Member $to): void
    {
        abort_unless((int) $transfer->to_member_id === (int) $to->getKey(), 404);
        if ($transfer->status !== TicketTransfer::STATUS_PENDING) {
            throw ValidationException::withMessages(['transfer' => 'この申し出はもう終わっています']);
        }
        $transfer->update(['status' => TicketTransfer::STATUS_DECLINED, 'responded_at' => Carbon::now()]);
        TicketNotices::transferAnswered($transfer);
    }

    public function accept(TicketTransfer $transfer, Member $to, string $attendeeName): Ticket
    {
        abort_unless((int) $transfer->to_member_id === (int) $to->getKey(), 404);

        $ticket = DB::transaction(function () use ($transfer, $to, $attendeeName) {
            $locked = TicketTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== TicketTransfer::STATUS_PENDING) {
                throw ValidationException::withMessages(['transfer' => 'この申し出はもう終わっています']);
            }
            $ticket = Ticket::query()->whereKey($locked->ticket_id)->lockForUpdate()->firstOrFail();
            $from = Member::query()->find($locked->from_member_id);
            if ($from === null || (int) $ticket->member_id !== (int) $from->getKey() || $ticket->status !== Ticket::STATUS_VALID || $ticket->checked_in_at !== null) {
                $locked->update(['status' => TicketTransfer::STATUS_CANCELED, 'responded_at' => Carbon::now()]);
                throw ValidationException::withMessages(['transfer' => 'このチケットはもう譲れなくなりました（払い戻し・入場済みなど）']);
            }
            $this->assertCanReceive($ticket, $to, true);

            $name = Str::trim($attendeeName);
            $ticket->update([
                'member_id' => $to->getKey(),
                'attendee_name' => $ticket->type?->admission === false ? null : mb_substr($name !== '' ? $name : MemberNames::plain($to), 0, 100),
                'code' => Ticket::newCode(),
            ]);
            $locked->update(['status' => TicketTransfer::STATUS_ACCEPTED, 'responded_at' => Carbon::now()]);
            $transfer->setRawAttributes($locked->getAttributes(), true);

            return $ticket;
        });
        TicketNotices::transferAnswered($transfer);

        return $ticket;
    }

    private function assertTransferable(Ticket $ticket, Member $from): void
    {
        abort_unless((int) $ticket->member_id === (int) $from->getKey(), 404);
        if ($ticket->status !== Ticket::STATUS_VALID) {
            throw ValidationException::withMessages(['transfer' => 'このチケットは使えないので譲れません']);
        }
        if ($ticket->checked_in_at !== null) {
            throw ValidationException::withMessages(['transfer' => '入場済みのチケットは譲れません']);
        }
        $this->assertEventNotOver($ticket);
    }

    private function assertEventNotOver(Ticket $ticket): void
    {
        $event = $ticket->event;
        if ($event === null || ($event->ends_at !== null && ! $event->ends_at->isFuture())) {
            throw ValidationException::withMessages(['transfer' => 'イベントが終わったので譲れません']);
        }
    }

    private function assertCanReceive(Ticket $ticket, Member $to, bool $accepting): void
    {
        $event = $ticket->event;
        $this->assertEventNotOver($ticket);
        $who = $accepting ? 'あなた' : 'この人';
        if (! TicketAccess::isBuyer($to) || ! TicketAccess::isAudience($to, $event)) {
            throw ValidationException::withMessages(['transfer' => "{$who}はこのイベントのチケットを持てません"]);
        }
        $from = $ticket->member;
        if ($from !== null && BlockLookup::hasAnyBlockBetween($from, $to)) {
            throw ValidationException::withMessages(['transfer' => $accepting ? '受け取れません' : 'この人には譲れません']);
        }
        $held = Ticket::query()->where('event_id', $event->id)->where('member_id', $to->getKey())->whereIn('status', Ticket::HOLDING)->count();
        if ($held + 1 > $event->max_per_member) {
            throw ValidationException::withMessages(['transfer' => "{$who}はこのイベントのチケットをもう {$event->max_per_member} 枚持っています（一人の上限）"]);
        }
    }
}
