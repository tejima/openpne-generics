<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\OperatesGroups;
use App\Features\Group\JoinPolicy;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\Lookup;
use App\Features\Priv8AiManager\LookupFailed;
use App\Models\GroupCategory;
use Illuminate\Console\Command;

/** priv8: サーバーの中の管理人が、頼まれたグループを作る（App\Features\Priv8AiManager\GroupOperator）。 */
class Priv8GroupCreateCommand extends Command
{
    use OperatesGroups;

    protected $signature = 'priv8:group:create
        {name : グループの名前}
        {--admin= : 管理者にするメンバー。省くと --by の人}
        {--member=* : ただのメンバーとして入れる人（何人でも。AI アカウントなど）}
        {--description= : 説明}
        {--approval : 参加を承認制にする（省くと誰でも参加できる）}
        {--secret : 隠した部屋にする（入っていない人には、名前も中身も見えない）}
        {--everyone : 全員が入るグループにする（いまのメンバーも、あとから来る人も）}
        {--category= : カテゴリ（id か名前）}'.self::COMMON_OPTIONS;

    protected $description = 'priv8: グループを作り、管理者とメンバーを決める（記録が残る）';

    public function handle(GroupOperator $operator): int
    {
        $context = $this->operationContext();
        if ($context === null) {
            return self::FAILURE;
        }
        $name = (string) $this->argument('name');

        try {
            $admin = $this->option('admin') ? Lookup::member((string) $this->option('admin')) : $context->requestedBy;
            $members = array_map(fn ($m) => Lookup::member((string) $m), (array) $this->option('member'));
            $categoryId = $this->category();
        } catch (LookupFailed $e) {
            return $this->report([$this->lookupRefused($context, 'create', $name, $e)]);
        }

        return $this->report($operator->create($context, $name, $admin, $this->option('description') ?: null,
            $this->option('approval') ? JoinPolicy::Approval : JoinPolicy::Open, $categoryId, $members, (bool) $this->option('secret'), (bool) $this->option('everyone')));
    }

    private function category(): ?int
    {
        $given = trim((string) $this->option('category'));
        if ($given === '') {
            return null;
        }
        $category = ctype_digit($given) ? GroupCategory::find((int) $given) : GroupCategory::where('name', $given)->first();
        if ($category === null) {
            throw new LookupFailed("「{$given}」というカテゴリはありません。");
        }

        return (int) $category->getKey();
    }
}
