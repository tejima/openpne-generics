<?php

namespace App\Features\Priv8Notify;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * priv8: priv8 の機能からの通知（通知の一覧と、そこからのプッシュで届く。メールは送らない）。
 * 文面は種類（type）ごとに Priv8NotificationRows::label が読む時に組み立てる。開く先は url（SNS の中のパス）。
 * 届ける前の確かめは、種類ごとの子のクラス（例: App\Features\Priv8Forms\FormNotice）が持つ。
 */
abstract class Priv8Notice extends Notification implements ShouldQueue
{
    use Queueable;

    public const KIND = 'priv8_notice';

    public const FORM_PUBLISHED = 'form_published';

    public const FORM_REMINDER = 'form_reminder';

    public const FORM_RESPONSES = 'form_responses';

    public const MAP_NOTE_REPLIED = 'map_note_replied';

    public const MAP_NOTE_RESOLVED = 'map_note_resolved';

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** 通知の一覧・既読の処理は、priv8 の通知として一つの種類にまとめる */
    public function databaseType(object $notifiable): string
    {
        return self::class;
    }
}
