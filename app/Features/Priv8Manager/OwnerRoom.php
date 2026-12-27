<?php

namespace App\Features\Priv8Manager;

use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: オーナーの部屋（manager-owner-room、2026-12-27）。オーナーと管理人だけが入っている、隠した部屋（SecretRooms）。
 *
 * 設置した直後の相談には、作りかけの考えや人の話も出る。全員が入る管理人室でそれをすると、あとから来た人に全部読まれてしまうので、
 * 最初の相談と、オーナーへの知らせはここでする。管理人室は、来た人みんなが頼みごとをする場所として残る。
 */
final class OwnerRoom
{
    private const VALUE = 'manager-owner-room';

    /** みんなの管理人室と同じ名前（2026-12-27） */
    public const NAME = ManagerRoom::NAME;

    /** はじめの版の名前。前に作った部屋は rename で今の名前にする */
    private const BEFORE = 'オーナーの部屋';

    public function __construct(private readonly GroupOperator $groups) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_owner_room') && SecretRooms::enabled() && ManagerRoom::enabled();
    }

    public static function id(): ?int
    {
        $id = ManagerRoom::enabled() ? app(SiteValues::class)->get(self::VALUE) : null;

        return $id === null ? null : (int) $id;
    }

    /** Priv8ServiceProvider の boot から: 保存した名前の印を外して見せる（プライベートチャンネルと同じやり方） */
    public static function register(): void
    {
        Group::retrieved(function (Group $group): void {
            $name = $group->getAttributes()['name'] ?? null;
            if (is_string($name) && preg_match('/^'.self::NAME.'-[0-9a-z]{20}$/u', $name) === 1) {
                $group->setRawAttributes(['name' => self::NAME] + $group->getAttributes(), true);
            }
        });
    }

    /** 前の名前で作った部屋を、今の名前にする。オーナーが付けかえた名前には触らない */
    public static function rename(): void
    {
        if (self::id() !== null) {
            DB::table('groups')->where('id', self::id())->where('name', self::BEFORE)->update(['name' => self::stored()]);
        }
    }

    /** groups.name は重複できないので、当てられない印を付けて保存する */
    private static function stored(): string
    {
        return self::NAME.'-'.Str::lower(Str::random(20));
    }

    /** オーナーの部屋。無ければ作る（消されていたら、作り直す） */
    public function ensure(Member $owner, Member $manager): ?Group
    {
        $room = self::id() === null ? null : SecretRooms::revealing(fn (): ?Group => Group::query()->find(self::id()));
        if ($room !== null || ! self::enabled()) {
            return $room;
        }

        return DB::transaction(function () use ($owner, $manager): ?Group {
            $made = $this->groups->create(new OperationContext($owner, 'ai-manager', 'owner-room'), self::stored(), $owner,
                'オーナーと管理人だけが入っている部屋です。ここで話したことは、ほかのメンバーには見えません。', members: [$manager], secret: true)[0];
            if (! $made->ok()) {
                return null;
            }
            $room = SecretRooms::revealing(fn (): Group => Group::query()->findOrFail($made->groupId));
            $room->update(['is_join_notification_enabled' => false]);
            GroupIcon::set((int) $room->getKey(), '🗝️');
            app(SiteValues::class)->set(self::VALUE, (int) $room->getKey());
            GroupOperation::query()->where('group_id', $room->getKey())->update(['group_name' => self::NAME]);

            return $room;
        });
    }
}
