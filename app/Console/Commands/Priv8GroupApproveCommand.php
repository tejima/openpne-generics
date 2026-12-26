<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が、グループへの参加の申請を承認する（App\Features\Priv8AiManager\GroupOperator）。 */
class Priv8GroupApproveCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:group:approve
        {group : グループ（id か名前）}
        {members* : 承認するメンバー（id・メールアドレス・名前。何人でも）}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: 参加の申請を承認する（申請が無ければ断る、記録が残る）';

    public function handle(GroupOperator $operator): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }

        try {
            $group = Lookup::group((string) $this->argument('group'));
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'approve', (string) $this->argument('group'), $e)]);
        }

        $results = [];
        foreach ((array) $this->argument('members') as $given) {
            try {
                $results[] = $operator->approve($context, $group, Lookup::member((string) $given));
            } catch (LookupFailed $e) {
                $results[] = $this->lookupRefused($context, 'approve', $group->name, $e, (int) $group->getKey());
            }
        }

        return $this->report($results);
    }
}
