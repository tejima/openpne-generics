<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が、グループの管理者・副管理者を決める（App\Features\Priv8AiManager\GroupOperator）。 */
class Priv8GroupRoleCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:group:role
        {group : グループ（id か名前）}
        {member : メンバー（id・メールアドレス・名前）}
        {role : admin（管理者。前の管理者はただのメンバーになる）・sub_admin（副管理者）・member（ただのメンバー）}
        {--join : メンバーでなければ、先にメンバーに入れる}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: グループの管理者・副管理者を決める（何度実行しても安全、記録が残る）';

    public function handle(GroupOperator $operator): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }

        $role = match ((string) $this->argument('role')) {
            'admin' => GroupRole::Admin,
            'sub_admin', 'sub-admin', 'subadmin' => GroupRole::SubAdmin,
            'member' => GroupRole::Member,
            default => null,
        };
        if ($role === null) {
            return $this->failWith('role は admin・sub_admin・member のどれかです。');
        }

        try {
            $group = Lookup::group((string) $this->argument('group'));
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'role', (string) $this->argument('group'), $e)]);
        }

        try {
            $member = Lookup::member((string) $this->argument('member'));
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'role', $group->name, $e, (int) $group->getKey())]);
        }

        $results = [];
        if ($this->option('join') && ! GroupMembership::isMember($group, $member)) {
            $results[] = $joined = $operator->add($context, $group, $member);
            if (! $joined->ok()) {
                return $this->report($results);
            }
        }
        $results[] = $operator->setRole($context, $group, $member, $role);

        return $this->report($results);
    }
}
