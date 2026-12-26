<?php

namespace App\Console\Commands;

use App\Features\Group\GroupRole;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use App\Features\Priv8GroupAdmins\Fixed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** priv8: サーバーの中の管理人が、一つのグループのメンバーと役割を見る（App\Features\Priv8AiManager）。 */
class Priv8GroupShowCommand extends Command
{
    protected $signature = 'priv8:group:show {group : グループ（id か名前）} {--json : JSON で出す}';

    protected $description = 'priv8: グループのメンバーと役割、参加の申請';

    public function handle(): int
    {
        try {
            $group = Lookup::group((string) $this->argument('group'));
        } catch (LookupFailed $e) {
            $this->option('json')
                ? $this->line(json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE))
                : $this->error($e->getMessage());

            return self::FAILURE;
        }

        $members = DB::table('group_members')
            ->join('members', 'members.id', '=', 'group_members.member_id')
            ->where('group_members.group_id', $group->id)
            ->orderByDesc('group_members.role')->orderBy('group_members.id')
            ->get(['members.id', 'members.name', 'members.owner_member_id', 'group_members.role'])
            ->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name, 'role' => GroupRole::from((int) $m->role)->slug(),
                'ai_account' => $m->owner_member_id !== null])
            ->all();
        $requests = DB::table('group_join_requests')
            ->join('members', 'members.id', '=', 'group_join_requests.member_id')
            ->where('group_join_requests.group_id', $group->id)
            ->orderBy('group_join_requests.created_at')->orderBy('members.id')
            ->get(['members.id', 'members.name'])
            ->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name])->all();

        $data = [
            'id' => (int) $group->id, 'name' => $group->name, 'description' => $group->description,
            'register_policy' => $group->register_policy->slug(), 'fixed' => Fixed::is($group),
            'members' => $members, 'join_requests' => $requests,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($data, JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info("{$group->name}（id {$group->id}、".($data['register_policy'] === 'approval' ? '承認制' : '誰でも参加できる').($data['fixed'] ? '、固定' : '').'）');
        $this->table(['id', '名前', '役割'], array_map(fn (array $m) => [
            $m['id'], $m['name'].($m['ai_account'] ? '（AI）' : ''), GroupOperator::label(GroupRole::from(match ($m['role']) {
                'admin' => GroupRole::Admin->value, 'sub_admin' => GroupRole::SubAdmin->value, default => GroupRole::Member->value,
            })),
        ], $members));
        if ($requests !== []) {
            $this->line('参加の申請: '.implode('・', array_column($requests, 'name')));
        }

        return self::SUCCESS;
    }
}
