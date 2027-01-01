<?php

namespace App\Features\Priv8Lunch;

use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Listeners\GroupEvent\NotifyEventCommentPosted;

/**
 * ランチランダマイザー: 20 人が「ランチ参加！」と書くと、みんなに 20 回届いてしまう。締め切りまでと、ランチランダマイザー君の書き込みは
 * 届けない（組と時刻は LunchNotice が 1 人に 1 つ知らせる）。くじのあとの、人の書き込み（「遅れます」など）は、いつもどおり届く
 */
class QuietLunch extends NotifyEventCommentPosted
{
    public function handle(EventCommentPosted $event): void
    {
        $day = app(Lunch::class)->settings() === null ? null : LunchDay::query()->where('event_id', $event->event->getKey())->first();
        if ($day === null || ($day->drawn_at !== null && ! $event->commenter->isAiAccount())) {
            parent::handle($event);
        }
    }
}
