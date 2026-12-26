<?php

namespace App\Features\Priv8MemberNames;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Priv8House\HouseHealth;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * priv8: メンバーの名前の2つの形（2026-12-19）。
 *
 * - plain: ニックネームそのもの（絵文字は入らない。App\Support\Priv8Emoji で禁止）
 * - decorated: ニックネームの後ろに、バッジにするグループ（App\Features\Priv8GroupFlags の as_badge）の絵文字を並べたもの。
 *   例: 「Taro🛡️🔥」（名前とバッジの間は空けない。2026-12-19）。バッジが無ければ plain と同じ。OpenPNE の外のアプリ（MCP など）が名前に所属を出したいときに使う
 *
 * バッジの並びはグループの id の順。1回のリクエストの中で1度だけ読む。
 */
class MemberNames
{
    /** @var array<int, list<array{groupId: int, name: string, emoji: string}>>|null */
    private ?array $signs = null;

    public static function plain(?Member $member): ?string
    {
        return $member?->name;
    }

    public static function decorated(?Member $member): ?string
    {
        if ($member === null) {
            return null;
        }
        $badges = app(self::class)->badgesOf((int) $member->getKey());

        return $badges === '' ? $member->name : $member->name.$badges;
    }

    /**
     * メンバーの参照（MemberRefSerializer::ref）の名前を、飾り付きの名前にしたもの。ジェネリックのアプリ（Flow・Stock・Map・Form）が
     * 誰が書いた・直したかを出すときに使う（2026-12-19）。SNS の画面は、名前とは別に components/name-signs で出す（設定 name_signs）
     *
     * @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}
     */
    public static function ref(Member $member): array
    {
        return ['name' => (string) self::decorated($member)] + MemberRefSerializer::ref($member);
    }

    /** バッジの絵文字を続けた文字列（無ければ空） */
    public function badgesOf(int $memberId): string
    {
        return implode('', array_column($this->all()[$memberId] ?? [], 'emoji'));
    }

    /**
     * バッジを持つメンバー全員の「メンバーの id => バッジの並び」。バッジのグループは少ないので、まとめて1度だけ読む。
     * AI の調子のグループ（HouseHealth）は AI の印なので、グループの管理者として入っている人には付けない
     *
     * @return array<int, list<array{groupId: int, name: string, emoji: string}>>
     */
    public function all(): array
    {
        if ($this->signs !== null) {
            return $this->signs;
        }
        $this->signs = [];
        if (! Feature::Group->enabled()) {
            return $this->signs;
        }
        try {
            $rows = DB::table('group_members as m')
                ->join('priv8_group_flags as f', 'f.group_id', '=', 'm.group_id')
                ->join('priv8_group_icons as i', 'i.group_id', '=', 'm.group_id')
                ->join('groups as g', 'g.id', '=', 'm.group_id')
                ->join('members as p', 'p.id', '=', 'm.member_id')
                ->where('f.as_badge', true)
                ->orderBy('m.group_id')
                ->get(['m.member_id', 'm.group_id', 'g.name', 'i.emoji', 'p.owner_member_id']);
        } catch (QueryException) {
            return $this->signs;
        }
        $status = $rows->isEmpty() ? [] : HouseHealth::groupIds(); // バッジが無ければ、調子のグループを読みに行かない
        foreach ($rows as $r) {
            if (in_array((int) $r->group_id, $status, true) && ($r->owner_member_id === null || ! HouseHealth::enabled())) {
                continue;
            }
            $this->signs[(int) $r->member_id][] = ['groupId' => (int) $r->group_id, 'name' => (string) $r->name, 'emoji' => (string) $r->emoji];
        }

        return $this->signs;
    }
}
