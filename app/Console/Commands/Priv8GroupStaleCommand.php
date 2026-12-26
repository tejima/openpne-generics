<?php

namespace App\Console\Commands;

use App\Features\Priv8AiManager\StaleGroups;
use Illuminate\Console\Command;

/**
 * priv8: しばらく動いていないグループを出す（App\Features\Priv8AiManager\StaleGroups）。読むだけで、何も消さない。
 * 見張り役が一日に一度これを見て、オーナーに整理を提案する。
 */
class Priv8GroupStaleCommand extends Command
{
    protected $signature = 'priv8:group:stale
        {--days=30 : この日数、動きの無いグループ}
        {--json : JSON で出す}';

    protected $description = 'priv8: しばらく動いていないグループ（固定のグループは除く。読むだけ）';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $rows = StaleGroups::find($days);

        if ($this->option('json')) {
            $this->line(json_encode(['days' => $days, 'groups' => $rows], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if ($rows === []) {
            $this->info("{$days}日以上動いていないグループはありません。");

            return self::SUCCESS;
        }
        $this->table(['id', '名前', '人数', '最後の動き'], array_map(fn (array $r) => [$r['id'], $r['name'], $r['members'], $r['last_activity_at']], $rows));

        return self::SUCCESS;
    }
}
