<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Listeners\GroupTopic\NotifyTopicCommentPosted;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\GroupTopic\TopicCommentedNotification;

/**
 * priv8: 管理人がだれか一人に話しかけたら、その人だけに知らせる。
 *
 * 管理人室は全員が入る部屋なので、いつもの知らせ方だと、新しい人を一人出迎えるたびに、前からいる全員に「コメントしました」が届いた（2027-01-01 の点検。12 人が入って、オーナーに 23 件）。
 * 人が書いたコメントの知らせは、そのまま。
 */
class NotifyTheOneCalled extends NotifyTopicCommentPosted
{
    public static ?Member $to = null;

    public function handle(TopicCommentPosted $event): void
    {
        if (self::$to === null) {
            parent::handle($event);

            return;
        }
        // Reply・Related の文は「あなたのトピックに」「あなたのコメントした」で、来たばかりの人には違う
        self::$to->notify((new TopicCommentedNotification($event->commenter, $event->topic, $event->comment, CommentReason::Group))
            ->locale(self::$to->locale ?? app()->getLocale()));
    }
}
