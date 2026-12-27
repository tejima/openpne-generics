<?php

namespace App\Console\Commands;

use App\Features\Group\GroupRole;
use App\Features\Priv8GroupAdmins\Fixed;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8SecretRoom\SeesSecretRooms;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** priv8: サーバーの中の管理人が、いまのグループを一覧で見る（App\Features\Priv8AiManager）。 */
class Priv8GroupListCommand extends Command
{
    use SeesSecretRooms;

    protected $signature = 'priv8:group:list {--for= : このメンバー（id）が入っている隠した部屋も出す。省くと隠した部屋は出ない} {--json : JSON で出す}';

    protected $description = 'priv8: グループの一覧（管理者・副管理者・人数・参加のしかた）';

    public function handle(): int
    {
        SecretRooms::actAs($this->option('for') === null ? null : Member::query()->find((int) $this->option('for')));
        $secret = DB::table('priv8_secret_rooms')->pluck('group_id')->all();
        $groups = Group::query()->orderBy('id')->get();
        $roles = DB::table('group_members')
            ->join('members', 'members.id', '=', 'group_members.member_id')
            ->whereIn('group_members.role', [GroupRole::Admin->value, GroupRole::SubAdmin->value])
            ->orderBy('group_members.id')
            ->get(['group_members.group_id', 'group_members.role', 'members.id', 'members.name'])
            ->groupBy('group_id');
        $counts = DB::table('group_members')->selectRaw('group_id, COUNT(*) AS n')->groupBy('group_id')->pluck('n', 'group_id');
        $pending = DB::table('group_join_requests')->selectRaw('group_id, COUNT(*) AS n')->groupBy('group_id')->pluck('n', 'group_id');

        $rows = $groups->map(function (Group $g) use ($roles, $counts, $pending, $secret): array {
            $mine = collect($roles->get($g->id, []));
            $pick = fn (GroupRole $r) => $mine->where('role', $r->value)->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name])->values()->all();

            return [
                'id' => (int) $g->id,
                'name' => $g->name,
                'members' => (int) ($counts[$g->id] ?? 0),
                'admin' => $pick(GroupRole::Admin)[0] ?? null,
                'sub_admins' => $pick(GroupRole::SubAdmin),
                'register_policy' => $g->register_policy->slug(),
                'join_requests' => (int) ($pending[$g->id] ?? 0),
                'fixed' => Fixed::is($g),
                'secret' => in_array((int) $g->id, array_map(intval(...), $secret), true),
            ];
        })->values()->all();

        if ($this->option('json')) {
            $this->line(json_encode(['groups' => $rows], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->table(['id', '名前', '人数', '管理者', '副管理者', '参加', '申請', '固定', '隠した部屋'], array_map(fn (array $r) => [
            $r['id'], $r['name'], $r['members'], $r['admin']['name'] ?? '（いない）',
            implode('・', array_column($r['sub_admins'], 'name')), $r['register_policy'] === 'approval' ? '承認制' : '誰でも',
            $r['join_requests'], $r['fixed'] ? '固定' : '', $r['secret'] ? '隠した部屋' : '',
        ], $rows));

        return self::SUCCESS;
    }
}
