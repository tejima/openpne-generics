<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が、グループへの参加の申請を断る（App\Features\Priv8AiManager\GroupOperator）。 */
class Priv8GroupDeclineCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:group:decline
        {group : グループ（id か名前）}
        {members* : 断るメンバー（id・メールアドレス・名前。何人でも）}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: 参加の申請を断る（何度実行しても安全、記録が残る）';

    public function handle(GroupOperator $operator): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }

        try {
            $group = Lookup::group((string) $this->argument('group'));
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'decline', (string) $this->argument('group'), $e)]);
        }

        $results = [];
        foreach ((array) $this->argument('members') as $given) {
            try {
                $results[] = $operator->decline($context, $group, Lookup::member((string) $given));
            } catch (LookupFailed $e) {
                $results[] = $this->lookupRefused($context, 'decline', $group->name, $e, (int) $group->getKey());
            }
        }

        return $this->report($results);
    }
}
