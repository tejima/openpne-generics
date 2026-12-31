<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Priv8AiManager\KitMaker;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が、頼まれたアンケート・チケット・Stock のページ・マップを作る（App\Features\Priv8AiManager\KitMaker）。 */
class Priv8KitMakeCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:kit:make
        {kind : form・tickets・stock・map・topic・blueprint・plan}
        {spec : 中身の JSON（title と、種類ごとの項目。KitMaker）}
        {--group= : そのグループ向けにする（id か名前）}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: アンケート・チケット・Stock のページ・マップを、頼んだ人の持ち物として作る（記録が残る）';

    public function handle(KitMaker $maker): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }
        $spec = json_decode((string) $this->argument('spec'), true);
        if (! is_array($spec)) {
            return $this->failWith('中身は JSON で渡してください。');
        }
        $group = null;
        if (($name = trim((string) $this->option('group'))) !== '') {
            try {
                $group = Lookup::group($name);
            } catch (LookupFailed $e) {
                return $this->report([$this->lookupRefused($context, 'make', $name, $e)]);
            }
        }

        return $this->report([$maker->make($context, (string) $this->argument('kind'), $spec, $group)]);
    }
}
