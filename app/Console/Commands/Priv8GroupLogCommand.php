<?php

namespace App\Console\Commands;

use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が行ったグループの操作の記録を見る（App\Features\Priv8AiManager\GroupOperation）。 */
class Priv8GroupLogCommand extends Command
{
    protected $signature = 'priv8:group:log
        {--group= : このグループだけ（id か名前）}
        {--limit=20 : 新しいものから何件}
        {--json : JSON で出す}';

    protected $description = 'priv8: グループの操作の記録（誰の頼みで、誰が、いつ、何をしたか）';

    public function handle(): int
    {
        $query = GroupOperation::query()->with(['requester:id,name', 'target:id,name'])->orderByDesc('id')
            ->limit(max(1, (int) $this->option('limit')));
        if (($given = (string) $this->option('group')) !== '') {
            try {
                $query->where('group_id', Lookup::group($given)->getKey());
            } catch (LookupFailed $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $rows = $query->get()->map(fn (GroupOperation $op) => [
            'id' => $op->id,
            'at' => $op->created_at?->toIso8601String(),
            'operation' => $op->operation,
            'group' => $op->group_name,
            'target' => $op->target?->name,
            'requested_by' => $op->requester?->name,
            'actor' => $op->actor,
            'via' => $op->via,
            'outcome' => $op->outcome,
            'message' => $op->message,
        ])->all();

        if ($this->option('json')) {
            $this->line(json_encode(['operations' => $rows], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->table(['日時', '頼んだ人', '操作した者', '受けた所', '結果', '内容'], array_map(fn (array $r) => [
            $r['at'], $r['requested_by'], $r['actor'], $r['via'], $r['outcome'], $r['message'],
        ], $rows));

        return self::SUCCESS;
    }
}
