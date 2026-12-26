<?php

namespace App\Features\Priv8Tickets;

use App\Features\Priv8MemberNames\MemberNames;
use App\Models\Member;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * priv8: 払い戻し・譲渡の知らせのメールの文面と送り先。メールが送れなくても操作は確定のまま。
 */
class TicketNotices
{
    public static function refunded(TicketOrder $order): void
    {
        $order->loadMissing(['event', 'tickets.type', 'member']);
        $title = self::title($order->event);
        $lines = [
            (string) ($order->details['name'] ?? '').' さん',
            '',
            "「{$title}」のチケットの注文（注文番号 {$order->id}）を取り消し、払い戻しました。",
            $order->amount > 0 ? '払い戻した金額: ¥'.number_format($order->amount).'（カード会社によって、明細に出るまで日数がかかります）' : '無料の申し込みを取り消しました。',
        ];
        if (Str::trim((string) $order->refund_reason) !== '') {
            $lines[] = '理由: '.Str::trim((string) $order->refund_reason);
        }
        $lines[] = '';
        $lines[] = '使えなくなったチケット:';
        foreach ($order->tickets as $t) {
            $lines[] = "- {$t->code}  {$t->type?->name}";
        }
        $notice = new TicketNoticeNotification('refunded', "【{$title}】チケットの払い戻し（注文 {$order->id}）", $lines);
        self::toMember($order->member, $notice);
        $contact = strtolower(Str::trim((string) ($order->details['email'] ?? '')));
        if ($contact !== '' && $contact !== strtolower(Str::trim((string) $order->member?->email)) && filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            self::safely(fn () => Notification::route('mail', $contact)->notify($notice));
        }
    }

    public static function transferOffered(TicketTransfer $transfer): void
    {
        $transfer->loadMissing(['ticket.event', 'ticket.type', 'from', 'to']);
        $title = self::title($transfer->ticket->event);
        $from = $transfer->from ? MemberNames::plain($transfer->from) : 'メンバー';
        self::toMember($transfer->to, new TicketNoticeNotification('transfer_offered', "【{$title}】{$from} さんからチケットが届いています", [
            "{$from} さんが「{$title}」のチケット（{$transfer->ticket->type?->name}）をあなたに譲ろうとしています。",
            '受け取るか断るかを、自分のチケットの画面で選んでください:',
            url('/tickets/mine'),
        ]));
    }

    public static function transferAnswered(TicketTransfer $transfer): void
    {
        $transfer->loadMissing(['ticket.event', 'ticket.type', 'from', 'to']);
        $title = self::title($transfer->ticket->event);
        $to = $transfer->to ? MemberNames::plain($transfer->to) : 'メンバー';
        $accepted = $transfer->status === TicketTransfer::STATUS_ACCEPTED;
        self::toMember($transfer->from, new TicketNoticeNotification($accepted ? 'transfer_accepted' : 'transfer_declined',
            $accepted ? "【{$title}】{$to} さんがチケットを受け取りました" : "【{$title}】{$to} さんがチケットの受け取りを断りました",
            $accepted
                ? ["「{$title}」のチケット（{$transfer->ticket->type?->name}）を {$to} さんが受け取りました。このチケットはあなたの画面から消え、前の番号・QR は使えなくなりました。"]
                : ["「{$title}」のチケット（{$transfer->ticket->type?->name}）を {$to} さんが断りました。チケットはあなたのまま使えます。"],
        ));
    }

    private static function title(?TicketEvent $event): string
    {
        return $event !== null && $event->title !== '' ? $event->title : 'イベント';
    }

    private static function toMember(?Member $member, TicketNoticeNotification $notice): void
    {
        if ($member !== null && Str::trim((string) $member->email) !== '') {
            self::safely(fn () => $member->notify($notice));
        }
    }

    private static function safely(\Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
