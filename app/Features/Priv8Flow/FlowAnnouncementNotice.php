<?php

namespace App\Features\Priv8Flow;

use App\Features\Member\MemberDisplayName;
use App\Features\Priv8Notify\Priv8Notice;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\MailFromAddress;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/**
 * priv8: Flow のお知らせの通知（flow-announcements-proto）。通知の一覧とプッシュ（SendWebPushNudge）に加えてメールでも届ける。
 * ふつうのトークの通知（ミュート・「何も通知しない」）とは別の種類なので、それらを切っていてもお知らせは届く。
 * メールは「レシート」も兼ねる（2026-12-24）: 本文を省かず、件名の頭・送り主・List-Id を決まった形にし、
 * List-Unsubscribe（ワンクリックで止められる）を付ける。AI のアカウントにはメール・プッシュを送らない（SuppressAiAccountNotifications）。
 */
class FlowAnnouncementNotice extends Priv8Notice
{
    public const FLOW_ANNOUNCEMENT = 'flow_announcement';

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly FlowAnnouncement $announcement) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Member && FlowAnnouncements::wantsMail($notifiable) ? ['database', 'mail'] : ['database'];
    }

    public function shouldSend(Member $notifiable, string $channel): bool
    {
        return FlowAnnouncements::enabled()
            && ! $notifiable->is_login_rejected
            && FlowAnnouncement::query()->whereKey($this->announcement->getKey())->exists();
    }

    /** @return array<string, mixed> */
    public function toArray(Member $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'type' => self::FLOW_ANNOUNCEMENT,
            'author_id' => $this->announcement->member_id,
            'announcement_id' => $this->announcement->getKey(),
            'title' => $this->announcement->title,
            'excerpt' => mb_strimwidth(Str::trim((string) $this->body()), 0, 200, '…'),
            'url' => $this->announcement->url(),
        ];
    }

    public function toMail(Member $notifiable): MailMessage
    {
        $a = $this->announcement;
        $author = $a->author;
        $site = sns_name();
        $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
        $unsubscribe = self::unsubscribeUrl($notifiable);

        $lines = [
            $site.' のお知らせです。',
            '',
            '送った人: '.($author === null ? '（退会したメンバー）' : MemberDisplayName::of($author)),
            '元のチャンネル: #'.($a->group?->name ?? ''),
            '',
            Str::trim((string) $this->body()),
            '',
            '開く: '.url($a->url()),
            '',
            '--',
            'このメールは記録用の写しです（お知らせはサイトの全員に届きます）。',
            '受け取らない: '.$unsubscribe,
            '受け取り方の案内: '.url('/flow/announcements/mail'),
        ];

        return (new MailMessage)
            ->from(MailFromAddress::sender(), $site)
            ->subject('['.$site.' お知らせ] '.$a->title)
            ->view(['text' => 'mail.template-text'], ['body' => implode("\n", $lines)])
            ->withSymfonyMessage(function (Email $message) use ($host, $unsubscribe) {
                $headers = $message->getHeaders();
                $headers->addTextHeader('List-Id', 'announcements <announcements.'.$host.'>');
                $headers->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                $headers->addTextHeader('X-Priv8-Kind', 'flow-announcement');
            });
    }

    /** 署名付きの「受け取らない」（ログインなしで、ワンクリックで止められる） */
    public static function unsubscribeUrl(Member $member): string
    {
        return URL::signedRoute('priv8.flow.announcements.unsubscribe', ['member' => $member->getKey()]);
    }

    private function body(): string
    {
        return (string) (GroupMessage::query()->find($this->announcement->message_id)?->body ?? '');
    }
}
