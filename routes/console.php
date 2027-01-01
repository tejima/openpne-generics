<?php

use App\Console\ScheduleOffset;
use App\Features\Home\Actions\PublishHomeIssue;
use App\Features\Priv8House\HouseHealth;
use App\Support\Housekeeping;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;

try {
    $offset = ScheduleOffset::minutes(config('openpne.schedule.offset_minutes'));
} catch (InvalidArgumentException $invalid) {
    $offset = null;
    // Only the scheduler's commands refuse, matched on the name Symfony resolved, because this file loads for every command, the queue worker included.
    Event::listen(CommandStarting::class, function (CommandStarting $event) use ($invalid): void {
        if (str_starts_with($event->command, 'schedule:')) {
            throw $invalid;
        }
    });
}

if ($offset !== null) {
    // Sweep expired pending tokens and invites (see each model's prunable()).
    Schedule::command('model:prune', ['--model' => Housekeeping::PRUNED])->cron(ScheduleOffset::daily('00:00', $offset));

    // Expired password reset links; also run by TickHousekeeping.
    Schedule::command('auth:clear-resets')->cron(ScheduleOffset::daily('00:00', $offset));

    // Spent OAuth codes, tokens and never-used clients; also run by TickHousekeeping.
    Schedule::command('openpne:prune-oauth')->cron(ScheduleOffset::daily('00:00', $offset));

    // Old notifications; also run by TickHousekeeping, a few seconds of it an hour. In the background for the reason below.
    Schedule::command('openpne:prune-notifications')->cron(ScheduleOffset::daily('00:00', $offset))->runInBackground();

    // In the background: this can run for minutes, and a per-minute systemd timer skips rather than
    // queues while the last `schedule:run` is still running, so the daily sweeps would go missing.
    Schedule::command('openpne:prune-link-cards')->cron(ScheduleOffset::weekly(0, '03:10', $offset))->runInBackground();

    // Foreground and unguarded against a double run: it costs seconds, and the unique on `issue_date`
    // makes an overlapping second run write nothing.
    Schedule::command('openpne:publish-home-issue')->cron(ScheduleOffset::daily(PublishHomeIssue::TIME, $offset));

    // priv8: Flow の終わった時間の枠を1巻ずつ残す（Priv8FlowKeepVolumesCommand）
    Schedule::command('priv8:flow-keep-volumes')->cron(ScheduleOffset::daily('05:45', $offset));

    // priv8: アンケートの締め切り前の催促と、作った人への回答のまとめ（Priv8FormsNotifyCommand）。毎時 25 分（ずらしの分も足す）
    Schedule::command('priv8:forms-notify')->cron(((25 + $offset) % 60 + 60) % 60 .' * * * *');

    // priv8: 明日の当番の催促（Priv8FlowShiftsRemindCommand、flow-shifts）。毎時 35 分（ずらしの分も足す）
    Schedule::command('priv8:flow-shifts-remind')->cron(((35 + $offset) % 60 + 60) % 60 .' * * * *');

    // priv8: 決済待ちのまま残ったチケットの注文を片付け、押さえた在庫を戻す（Priv8TicketsReleaseStaleCommand）
    Schedule::command('priv8:tickets-release-stale')->everyFiveMinutes()->withoutOverlapping();

    // priv8: ランチランダマイザーの時計（App\Features\Priv8Lunch）。使い始めていなければ、何もしない
    Schedule::command('priv8:lunch-tick')->everyFiveMinutes()->withoutOverlapping(5);

    // priv8: 定期実行の bot の調子を見て、「AI 正常」「AI トラブル」のグループに入れ替える（Priv8AiStatusCommand、name-signs）
    if (HouseHealth::enabled()) {
        Schedule::command('priv8:ai-status')->everyFiveMinutes()->withoutOverlapping(10);
    }

    // priv8: 「AI の家」の無料の AI を起こす（Priv8HouseWakeCommand、ai-house）。数分かかることがあるので、裏で 1 つだけ走らせる
    if (config('priv8.house') && config('priv8.house_wake')) {
        Schedule::command('priv8:house-wake')->everyMinute()->withoutOverlapping(10)->runInBackground();
    }
}
