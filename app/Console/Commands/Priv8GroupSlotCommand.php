<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/** priv8: サーバーの中の管理人が、頼まれた時間の枠（朝会など）を Flow に作る（App\Features\Priv8AiManager\GroupOperator）。 */
class Priv8GroupSlotCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:group:slot
        {group : グループ（id か名前）}
        {title : 枠の題}
        {--at= : 始まり。サイトの時刻で、2026-12-27T09:00 か、09:00（次に来るその時刻）}
        {--minutes=60 : 長さ（分）}
        {--repeat=none : none・daily（毎日）・weekly（毎週）}
        {--art= : 挿絵（meeting・morning・evening・meal・making・camp）}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: Flow のチャンネルに時間の枠を作る（同じ枠があれば作らない、記録が残る）';

    public function handle(GroupOperator $operator): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }
        $at = trim((string) $this->option('at'));
        try {
            $start = $at === '' ? null : CarbonImmutable::parse($at, config('app.timezone'));
        } catch (Throwable) {
            $start = null;
        }
        if ($start === null) {
            return $this->failWith('--at に、始まりの時刻を 09:00 か 2026-12-27T09:00 の形で指定してください。');
        }
        if (preg_match('/^\d{1,2}:\d{2}$/', $at) === 1 && $start->isPast()) {
            $start = $start->addDay();
        }

        try {
            $group = Lookup::group((string) $this->argument('group'));
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'slot', (string) $this->argument('group'), $e)]);
        }

        return $this->report([$operator->addSlot($context, $group, (string) $this->argument('title'), $start,
            (int) $this->option('minutes'), (string) $this->option('repeat'), (string) $this->option('art'))]);
    }
}
