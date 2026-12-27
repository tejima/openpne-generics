<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use App\Models\GroupCategory;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が、グループの名前・説明・カテゴリを変える（App\Features\Priv8AiManager\GroupOperator）。 */
class Priv8GroupUpdateCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:group:update
        {group : グループ（id か名前）}
        {--name= : 新しい名前}
        {--description= : 新しい説明（"" で消す）}
        {--category= : カテゴリ（id か名前。none で外す）}
        {--secret= : on で隠した部屋にする、off で一覧に戻す}
        {--everyone= : on で全員が入るグループにする、off でやめる}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: グループの名前・説明・カテゴリを変える（何度実行しても安全、記録が残る）';

    public function handle(GroupOperator $operator): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }
        if ($this->option('name') === null && $this->option('description') === null && $this->option('category') === null
            && ! in_array($this->option('secret'), ['on', 'off'], true) && ! in_array($this->option('everyone'), ['on', 'off'], true)) {
            return $this->failWith('--name・--description・--category・--secret（on か off）・--everyone（on か off）のどれかを指定してください。');
        }

        try {
            $group = Lookup::group((string) $this->argument('group'));
            $categoryId = $this->category();
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'update', (string) $this->argument('group'), $e)]);
        }

        $name = $this->option('name');
        $description = $this->option('description');

        $results = $name === null && $description === null && $categoryId === null ? [] : [$operator->update($context, $group, is_string($name) ? $name : null,
            is_string($description) ? $description : null, $categoryId)];
        if (in_array($this->option('secret'), ['on', 'off'], true)) {
            $results[] = $operator->secret($context, $group->refresh(), $this->option('secret') === 'on');
        }

        if (in_array($this->option('everyone'), ['on', 'off'], true)) {
            $results[] = $operator->everyone($context, $group->refresh(), $this->option('everyone') === 'on');
        }

        return $this->report($results);
    }

    /** null は変えない、0 は外す */
    private function category(): ?int
    {
        $given = $this->option('category');
        if (! is_string($given)) {
            return null;
        }
        $given = trim($given);
        if ($given === 'none' || $given === '') {
            return 0;
        }
        $category = ctype_digit($given) ? GroupCategory::find((int) $given) : GroupCategory::where('name', $given)->first();
        if ($category === null) {
            throw new LookupFailed("「{$given}」というカテゴリはありません。");
        }

        return (int) $category->getKey();
    }
}
