<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\TalkReadCursor;
use App\Features\Member\MemberDisplayName;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * priv8: Flow のお知らせ（@everyone、flow-announcements-proto、試作。設定 PRIV8_FLOW_ANNOUNCEMENTS）。
 *
 * - 付けられるのはサイトの管理者だけ（SiteAdmin）。ふつうに書き込んだあと、その書き込みをお知らせにする（2段にして、
 *   上限に達していてもふつうの書き込みとしては残る）
 * - 届く相手はサイトのメンバー全員（ログインを止められた人と書いた人を除く）。グループに入っていない人にも届くよう、
 *   全員のグループ（設定 PRIV8_FLOW_ANNOUNCEMENTS_GROUP）に写す。写しは通知を出さない（お知らせの通知が代わり）。画像は写さない
 * - 回数の上限はサイト全体で、日本時間の日・暦の月で数える（既定 2・10）
 * - 読むまでその人の上の帯に残す（読んだ印は priv8_flow_announcement_reads）。再通知はしない
 */
class FlowAnnouncements
{
    public const TOKEN = '@everyone';

    /** 書いてからお知らせにできるまでの猶予（ふつうに出したあと確かめて付ける間） */
    public const GRACE_MINUTES = 10;

    /** 上の帯に出す未読は、この日数より新しいものだけ（あとから入った人に昔のお知らせを積まない） */
    public const UNREAD_DAYS = 30;

    public const RECENT = 100;

    public const TZ = 'Asia/Tokyo';

    public static function enabled(): bool
    {
        return (bool) config('priv8.flow_announcements');
    }

    public static function canAnnounce(?Member $member): bool
    {
        return self::enabled() && SiteAdmin::is($member);
    }

    public static function everyoneGroup(): ?Group
    {
        $id = config('priv8.flow_announcements_group');

        return $id === null ? null : Group::query()->find((int) $id);
    }

    /** @return array{daily: int, monthly: int, todayLeft: int, monthLeft: int} */
    public static function quota(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(self::TZ);
        $tz = (string) config('app.timezone');
        $daily = max(0, (int) config('priv8.flow_announcements_daily', 2));
        $monthly = max(0, (int) config('priv8.flow_announcements_monthly', 10));
        $today = FlowAnnouncement::query()->where('created_at', '>=', $now->startOfDay()->setTimezone($tz))->count();
        $month = FlowAnnouncement::query()->where('created_at', '>=', $now->startOfMonth()->setTimezone($tz))->count();

        return [
            'daily' => $daily,
            'monthly' => $monthly,
            'todayLeft' => max(0, $daily - $today),
            'monthLeft' => max(0, $monthly - $month),
        ];
    }

    /** お知らせの見出し: @everyone を除いた最初の行 */
    public static function titleOf(string $body): string
    {
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            $line = Str::trim(str_replace(self::TOKEN, '', $line));
            if ($line !== '') {
                return mb_strimwidth($line, 0, 100, '…');
            }
        }

        return 'お知らせ';
    }

    /**
     * 書き込みをお知らせにして、写し・通知まで行う。
     *
     * @throws RuntimeException 'forbidden'・'not-yours'・'too-old'・'already'・'limit'
     */
    public static function announce(Member $author, GroupMessage $message, ?CarbonImmutable $now = null): FlowAnnouncement
    {
        $now ??= CarbonImmutable::now();
        if (! self::canAnnounce($author) || PrivateChannels::isPrivate((int) $message->group_id)) {
            throw new RuntimeException('forbidden');
        }
        if ((int) $message->member_id !== (int) $author->getKey()) {
            throw new RuntimeException('not-yours');
        }
        if (CarbonImmutable::instance($message->created_at)->addMinutes(self::GRACE_MINUTES)->lt($now)) {
            throw new RuntimeException('too-old');
        }

        $announcement = DB::transaction(function () use ($author, $message, $now): FlowAnnouncement {
            // 上限を数える間、ほかのお知らせを待たせる（同時に2つ出して上限を越えないように）
            DB::table('priv8_flow_announcements')->lockForUpdate()->count();
            if (FlowAnnouncement::query()->where('message_id', $message->getKey())->exists()) {
                throw new RuntimeException('already');
            }
            $quota = self::quota($now);
            if ($quota['todayLeft'] < 1 || $quota['monthLeft'] < 1) {
                throw new RuntimeException('limit');
            }

            $copy = self::copy($author, $message);
            $recipients = self::recipients($author)->count();

            $announcement = FlowAnnouncement::query()->create([
                'group_id' => $message->group_id,
                'message_id' => $message->getKey(),
                'copy_message_id' => $copy?->getKey(),
                'member_id' => $author->getKey(),
                'title' => self::titleOf((string) $message->body),
                'recipients' => $recipients,
            ]);
            self::markRead($author, (int) $announcement->getKey(), $now);

            return $announcement;
        });

        // 届けるのは確定してから（ShouldQueue。届ける時にお知らせがまだあるかを確かめ直す）
        Notification::send(self::recipients($author)->all(), new FlowAnnouncementNotice($announcement));

        return $announcement;
    }

    /** 全員のグループへの写し（元が全員のグループなら写さない） */
    private static function copy(Member $author, GroupMessage $message): ?GroupMessage
    {
        $everyone = self::everyoneGroup();
        if ($everyone === null || (int) $everyone->getKey() === (int) $message->group_id) {
            return null;
        }
        $copy = GroupMessage::query()->create([
            'group_id' => $everyone->getKey(),
            'member_id' => $author->getKey(),
            'body' => (string) $message->body,
        ]);
        // 書いた人には、自分の写しを未読にしない（CreateGroupMessage と同じ）
        TalkReadCursor::advance((int) $everyone->getKey(), (int) $author->getKey(), CarbonImmutable::instance($copy->created_at), (int) $copy->getKey());

        return $copy;
    }

    /** @return Collection<int, Member> */
    public static function recipients(Member $author)
    {
        return Member::query()
            ->where('is_login_rejected', false)
            ->whereKeyNot($author->getKey())
            ->orderBy('id')
            ->get();
    }

    public static function markRead(Member $member, int $announcementId, ?CarbonImmutable $now = null): void
    {
        DB::table('priv8_flow_announcement_reads')->insertOrIgnore([
            'announcement_id' => $announcementId,
            'member_id' => $member->getKey(),
            'read_at' => ($now ?? CarbonImmutable::now())->setTimezone((string) config('app.timezone')),
        ]);
    }

    /** 書き込み（元か写し）を開いたら、そのお知らせを読んだことにする（通知・メールのリンクは ?m= で開く） */
    public static function markReadByMessage(Member $member, int $messageId): void
    {
        if (! self::enabled()) {
            return;
        }
        FlowAnnouncement::query()
            ->where(fn ($q) => $q->where('message_id', $messageId)->orWhere('copy_message_id', $messageId))
            ->pluck('id')
            ->each(fn ($id) => self::markRead($member, (int) $id));
    }

    public static function wantsMail(Member $member): bool
    {
        return ! DB::table('priv8_flow_announcement_mail_offs')->where('member_id', $member->getKey())->exists();
    }

    public static function setMail(Member $member, bool $enabled): void
    {
        if ($enabled) {
            DB::table('priv8_flow_announcement_mail_offs')->where('member_id', $member->getKey())->delete();

            return;
        }
        DB::table('priv8_flow_announcement_mail_offs')->insertOrIgnore(['member_id' => $member->getKey(), 'created_at' => now()]);
    }

    /**
     * 画面に渡すもの: 付けられるか・残りの回数、未読（上の帯）、最近のお知らせの書き込み（見た目を変える）
     *
     * @return array<string, mixed>
     */
    public static function state(Member $member, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $canAnnounce = self::canAnnounce($member);
        $recent = FlowAnnouncement::query()
            ->with(['group', 'author'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::RECENT)
            ->get();
        $readIds = DB::table('priv8_flow_announcement_reads')
            ->where('member_id', $member->getKey())
            ->whereIn('announcement_id', $recent->pluck('id'))
            ->pluck('announcement_id')->map(fn ($id) => (int) $id)->all();
        $readCounts = $canAnnounce
            ? DB::table('priv8_flow_announcement_reads')->whereIn('announcement_id', $recent->pluck('id'))
                ->groupBy('announcement_id')->select('announcement_id', DB::raw('count(*) as n'))->pluck('n', 'announcement_id')->all()
            : [];
        $since = $now->subDays(self::UNREAD_DAYS);

        $unread = $recent
            ->filter(fn (FlowAnnouncement $a) => ! in_array((int) $a->id, $readIds, true)
                && (int) $a->member_id !== (int) $member->getKey()
                && CarbonImmutable::instance($a->created_at)->gte($since))
            ->sortBy([['created_at', 'asc'], ['id', 'asc']])
            ->map(fn (FlowAnnouncement $a) => [
                'id' => (int) $a->id,
                'title' => $a->title,
                'at' => CarbonImmutable::instance($a->created_at)->toIso8601String(),
                'author' => $a->author === null ? null : MemberDisplayName::of($a->author),
                'origin' => $a->group?->name,
                'url' => $a->url(),
            ])->values()->all();

        $messages = [];
        foreach ($recent as $a) {
            $info = [
                'announcementId' => (int) $a->id,
                'origin' => $a->group?->name,
                'originGroupId' => (int) $a->group_id,
                // 読んだ人の数は管理者にだけ見せる（書いた人を含む）
                'reads' => $canAnnounce ? (int) ($readCounts[$a->id] ?? 0) : null,
                'recipients' => $canAnnounce ? (int) $a->recipients + 1 : null,
            ];
            $messages[(string) $a->message_id] = $info + ['copy' => false];
            if ($a->copy_message_id !== null) {
                $messages[(string) $a->copy_message_id] = $info + ['copy' => true];
            }
        }

        return [
            'canAnnounce' => $canAnnounce,
            'quota' => $canAnnounce ? self::quota($now) : null,
            'everyoneGroup' => self::everyoneGroup()?->name,
            'unread' => $unread,
            'messages' => (object) $messages,
            'mail' => self::wantsMail($member),
        ];
    }
}
