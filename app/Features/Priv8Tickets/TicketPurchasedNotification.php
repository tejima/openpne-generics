<?php

namespace App\Features\Priv8Tickets;

use App\Models\Member;
use App\Support\MailFromAddress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * priv8: チケットを買った人への確認のメール（上流の通知の仕組みに乗せる。キューで送る）。
 * 送り先は SNS に登録したメール。申込のときに入れた連絡先のメールが違えば、そちらにも同じものを送る
 * （TicketMail::send）。通知の一覧には出さない（「自分のチケット」がその代わり）。
 */
class TicketPurchasedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $orderId)
    {
        $this->afterCommit();
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return ! ($notifiable instanceof Member && $notifiable->is_login_rejected);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = TicketOrder::query()->with(['event', 'tickets.type'])->findOrFail($this->orderId);
        $event = $order->event;
        $title = $event->title !== '' ? $event->title : 'イベント';

        $lines = [
            (string) ($order->details['name'] ?? '').' さん',
            '',
            "「{$title}」のチケットを購入しました。",
            '',
        ];
        if ($event->starts_at !== null) {
            $lines[] = '日時: '.$event->starts_at->timezone('Asia/Tokyo')->format('Y年n月j日 H:i')
                .($event->ends_at !== null ? ' 〜 '.$event->ends_at->timezone('Asia/Tokyo')->format('n月j日 H:i') : '');
        }
        if ($event->venue !== null) {
            $lines[] = "会場: {$event->venue}";
        }
        $lines[] = "注文番号: {$order->id}";
        $lines[] = '合計: '.($order->amount === 0 ? '無料' : '¥'.number_format($order->amount));
        $lines[] = '';
        $lines[] = 'チケット:';
        foreach ($order->tickets as $ticket) {
            $lines[] = "- {$ticket->code}  {$ticket->type?->name}".($ticket->attendee_name ? "（{$ticket->attendee_name}）" : '');
        }
        $lines[] = '';
        $lines[] = '入口で番号か QR を見せてください。会場は電波が弱いので、チケットの画面を保存しておいてください:';
        $lines[] = url('/tickets/mine');
        if (Str::trim((string) $event->refund_policy) !== '') {
            $lines[] = '';
            $lines[] = 'キャンセル・払い戻し:';
            $lines[] = Str::trim((string) $event->refund_policy);
        }

        return (new MailMessage)
            ->from(MailFromAddress::sender(), sns_name())
            ->subject("【{$title}】チケットの購入（注文 {$order->id}）")
            ->view(['text' => 'mail.template-text'], ['body' => implode("\n", $lines)]);
    }
}
