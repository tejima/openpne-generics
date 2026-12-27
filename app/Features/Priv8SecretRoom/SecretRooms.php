<?php

namespace App\Features\Priv8SecretRoom;

use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Models\Group;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * priv8: 隠した部屋（secret-room、2026-12-27。設置から仕上げまでの点検で「存在も知られたくない部屋」が作れなかった）。
 *
 * 中身はふつうのグループで、入っている人は今までどおり使える。入っていない人には、名前も中身も無いものにする
 * （Group の問い合わせすべてに付ける条件。プライベートチャンネルと同じやり方）。サイトの管理者にも、入っていなければ出さない。
 * 入れるのは、中の管理者か、中の人に頼まれた管理人だけ。
 *
 * - ログインの無い所（コマンドなど）にも出さない。だれかの頼みで動くコマンドは、その人の目で見る（actAs）
 * - 順番待ちの仕事（通知など）は、中の人の書き込みから始まり、受け取る人は起こす側が選んでいるので、隠さない
 * - 設定を切ると新しくは作れない。すでに隠した部屋は隠れたまま残る
 */
final class SecretRooms
{
    public const SCOPE = 'priv8_secret_room';

    public const ICON = '🤫';

    private static int $revealing = 0;

    private static ?int $actor = null;

    public static function enabled(): bool
    {
        return (bool) config('priv8.secret_room');
    }

    /** Priv8ServiceProvider の boot から。設定に関わらず掛ける */
    public static function register(): void
    {
        Group::addGlobalScope(self::SCOPE, self::scope(...));
        // どの画面から変えても、中身は入っている人だけ・参加は承認制のまま
        Group::updating(function (Group $group): void {
            if ($group->isDirty(['topic_read_access', 'register_policy', 'is_default']) && self::is((int) $group->getKey())) {
                $group->forceFill(self::CLOSED);
            }
        });
        // 消した部屋の名前を、操作の記録に残さない
        Group::deleting(function (Group $group): void {
            if (self::is((int) $group->getKey())) {
                GroupOperation::query()->where('group_id', $group->getKey())->delete();
            }
        });
        Event::listen(JobProcessing::class, function (): void {
            self::$revealing++;
        });
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function (): void {
            self::$revealing = max(0, self::$revealing - 1);
        });
    }

    private const array CLOSED = ['topic_read_access' => TopicReadAccess::MembersOnly, 'register_policy' => JoinPolicy::Approval, 'is_default' => false];

    /** Group のグローバルスコープ */
    public static function scope(Builder $query): void
    {
        if (self::$revealing === 0) {
            $query->whereNotIn($query->getModel()->qualifyColumn('id'), self::hiddenFrom(self::viewerId()));
        }
    }

    /** その人（null はログインの無い所）に隠すグループの番号 */
    public static function hiddenFrom(?int $viewer): QueryBuilder
    {
        return DB::table('priv8_secret_rooms')->select('priv8_secret_rooms.group_id')
            ->when($viewer !== null, fn (QueryBuilder $q) => $q->whereNotIn(
                'priv8_secret_rooms.group_id',
                DB::table('group_members as priv8_secret_seats')->where('priv8_secret_seats.member_id', $viewer)->select('priv8_secret_seats.group_id'),
            ));
    }

    /**
     * スコープを外して動かす。退会の片付けのように、中にいない人が触る必要のある所だけで使う
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function revealing(callable $do): mixed
    {
        self::$revealing++;
        try {
            return $do();
        } finally {
            self::$revealing--;
        }
    }

    /** コマンドが、この人の目で見る（null でやめる）。SeesSecretRooms が終わりに必ずやめる */
    public static function actAs(?Member $member): void
    {
        self::$actor = $member === null ? null : (int) $member->getKey();
    }

    public static function is(int $groupId): bool
    {
        return DB::table('priv8_secret_rooms')->where('group_id', $groupId)->exists();
    }

    /** 隠す。中にいる人はそのまま残る */
    public static function hide(Group $group): void
    {
        DB::transaction(function () use ($group): void {
            $now = now();
            DB::table('priv8_secret_rooms')->insertOrIgnore(['group_id' => $group->getKey(), 'created_at' => $now, 'updated_at' => $now]);
            $group->forceFill(self::CLOSED)->save();
            GroupFlags::set((int) $group->getKey(), ['unlisted' => true, 'on_top' => false, 'on_profile' => false, 'as_badge' => false]);
            if ((GroupIcon::many([(int) $group->getKey()])[(int) $group->getKey()] ?? null) === null) {
                GroupIcon::set((int) $group->getKey(), self::ICON);
            }
            DB::table('group_join_requests')->where('group_id', $group->getKey())->delete();
        });
        ViewerRelations::flush();
    }

    /** 一覧に戻す。中の会話が急に読まれないよう、読めるのは入っている人だけ・参加は承認制のままにする */
    public static function show(Group $group): void
    {
        DB::table('priv8_secret_rooms')->where('group_id', $group->getKey())->delete();
        GroupFlags::set((int) $group->getKey(), ['unlisted' => false, 'on_profile' => true]);
        ViewerRelations::flush();
    }

    /** 管理人の AI に見せたり、ほかの人に知らせたりしない部屋か（プライベートチャンネルか、隠した部屋） */
    public static function closed(int $groupId): bool
    {
        return PrivateChannels::isPrivate($groupId) || self::is($groupId);
    }

    /** closed の部屋の番号（問い合わせの条件に使う） */
    public static function closedIds(): QueryBuilder
    {
        return DB::table('priv8_private_channels')->select('group_id')->union(DB::table('priv8_secret_rooms')->select('group_id'));
    }

    private static function viewerId(): ?int
    {
        $viewer = auth()->user();

        return self::$actor ?? ($viewer instanceof Member ? (int) $viewer->getKey() : null);
    }
}
