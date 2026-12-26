<?php

namespace App\Features\Priv8Tickets;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * priv8: 確認のメールを送る先。SNS に登録したメールへ通知として送り、申込で入れた連絡先のメールが
 * 違えば、そちらにも同じものを送る。メールが送れなくても購入は確定のまま（キューで送るので、ここでは失敗しない）。
 */
class TicketMail
{
    public static function send(TicketOrder $order): void
    {
        try {
            $member = $order->member;
            $notification = new TicketPurchasedNotification((int) $order->id);
            $registered = $member !== null ? strtolower(Str::trim((string) $member->email)) : '';
            if ($member !== null && $registered !== '') {
                $member->notify($notification);
            }
            $contact = strtolower(Str::trim((string) ($order->details['email'] ?? '')));
            if ($contact !== '' && $contact !== $registered && filter_var($contact, FILTER_VALIDATE_EMAIL)) {
                Notification::route('mail', $contact)->notify(new TicketPurchasedNotification((int) $order->id));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
