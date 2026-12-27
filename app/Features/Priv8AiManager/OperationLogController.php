<?php

namespace App\Features\Priv8AiManager;

use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Member;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * priv8: AI 管理人がコマンドで行ったグループの操作の記録（priv8_group_operations）を、新しい順に見るページ（/priv8/ai-manager/log、
 * 2026-12-23）。見られるのはサイト管理者と、AI アカウントの持ち主（オーナー）だけ。ほかの人には無いページとして 404。
 */
class OperationLogController
{
    public const PER_PAGE = 50;

    public static function canView(?Member $member): bool
    {
        return SiteAdmin::is($member)
            || ($member !== null && ! $member->isAiAccount() && ! $member->is_login_rejected && $member->aiAccounts()->exists());
    }

    public function index(Request $request): Response
    {
        /** @var Member $member */
        $member = $request->user();
        abort_unless(config('priv8.ai_manager') && self::canView($member), 404);

        $page = GroupOperation::query()
            // 隠した部屋のことは、入っている人にだけ見せる
            ->where(fn ($q) => $q->whereNull('group_id')->orWhereNotIn('group_id', SecretRooms::hiddenFrom((int) $member->getKey())))
            ->with(['requester:id,name', 'approver:id,name', 'target:id,name', 'group:id,name'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $person = fn (?Member $m) => $m === null ? null : ['id' => (int) $m->id, 'name' => $m->name];

        return Inertia::render('priv8/ai-manager-log', [
            'operations' => collect($page->items())->map(fn (GroupOperation $op) => [
                'id' => $op->id,
                'at' => $op->created_at?->toIso8601String(),
                'operation' => $op->operation,
                'group' => $op->group !== null ? ['id' => (int) $op->group->id, 'name' => $op->group->name] : null,
                'groupName' => $op->group_name,
                'target' => $person($op->target),
                'requester' => $person($op->requester),
                'approver' => $person($op->approver),
                'actor' => $op->actor,
                'via' => $op->via,
                'outcome' => $op->outcome,
                'message' => $op->message,
            ])->values()->all(),
            'page' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
