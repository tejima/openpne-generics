<?php

namespace App\Features\Priv8Audit;

use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: 監査ログの最小形（Kiez Burn の調べ #10、PRIV8_AUDIT）。「誰が・いつ・誰の・何を」を一行ずつ足すだけ。
 * 直す・消す道は作らない。設定がオフなら何も書かない。
 */
class Audit
{
    public static function enabled(): bool
    {
        return (bool) config('priv8.audit');
    }

    /** @param array<string, mixed> $detail */
    public static function record(?Member $actor, string $action, string $subjectType, ?int $subjectId, ?int $targetMemberId = null, array $detail = []): void
    {
        if (! self::enabled()) {
            return;
        }
        DB::table('priv8_audit_logs')->insert([
            'actor_member_id' => $actor?->getKey(),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'target_member_id' => $targetMemberId,
            'detail' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
