<?php

namespace App\Features\Priv8Manager;

use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: オーナーの部屋（manager-owner-room、2026-12-27）。オーナーと管理人だけが入っている、隠した部屋（SecretRooms）。
 *
 * 設置した直後の相談には、作りかけの考えや人の話も出る。全員が入る管理人室でそれをすると、あとから来た人に全部読まれてしまうので、
 * 最初の相談と、オーナーへの知らせはここでする。管理人室は、来た人みんなが頼みごとをする場所として残る。
 */
final class OwnerRoom
{
    private const VALUE = 'manager-owner-room';

    public const NAME = 'オーナーの部屋';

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

    /** オーナーの部屋。無ければ作る（消されていたら、作り直す） */
    public function ensure(Member $owner, Member $manager): ?Group
    {
        $room = self::id() === null ? null : SecretRooms::revealing(fn (): ?Group => Group::query()->find(self::id()));
        if ($room !== null || ! self::enabled()) {
            return $room;
        }

        return DB::transaction(function () use ($owner, $manager): ?Group {
            $name = SecretRooms::revealing(fn (): bool => Group::query()->where('name', self::NAME)->exists()) ? self::NAME.' '.now()->format('Ymd-His') : self::NAME;
            $made = $this->groups->create(new OperationContext($owner, 'ai-manager', 'owner-room'), $name, $owner,
                'オーナーと管理人だけが入っている部屋です。ここで話したことは、ほかのメンバーには見えません。', members: [$manager], secret: true)[0];
            if (! $made->ok()) {
                return null;
            }
            $room = SecretRooms::revealing(fn (): Group => Group::query()->findOrFail($made->groupId));
            $room->update(['is_join_notification_enabled' => false]);
            GroupIcon::set((int) $room->getKey(), '🗝️');
            app(SiteValues::class)->set(self::VALUE, (int) $room->getKey());

            return $room;
        });
    }
}
