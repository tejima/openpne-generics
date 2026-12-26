<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp;

use App\Features\Priv8MemberNames\MemberNames;
use App\Mcp\McpAbilities;
use App\Mcp\Tools\McpTool;
use App\Models\Member;
use App\Support\Feature;
use Laravel\Mcp\Response;

/**
 * priv8: SNS 本体の、上流の MCP にまだ無い操作の道具の土台（priv8-mcp）。設定 priv8.sns_mcp（PRIV8_SNS_MCP、既定オフ）と、
 * それぞれの機能（Feature）が入っているときだけ出る。権限は画面と同じで、上流の Action・Access をそのまま通す。
 * 上流が同じ道具を足したら、こちらを消す。
 */
abstract class SnsTool extends McpTool
{
    /** この道具が使う機能。null なら機能の入切を見ない */
    protected function feature(): ?Feature
    {
        return null;
    }

    protected function hasSomethingToOffer(): bool
    {
        return (bool) config('priv8.sns_mcp') && ($this->feature()?->enabled() ?? true);
    }

    protected function writeRefusal(Member $member): ?Response
    {
        return $member->tokenCan(McpAbilities::WRITE) ? null : Response::error(self::MISSING_WRITE);
    }

    /** @return array{memberId: int, name: string|null, isAi: bool}|null */
    protected static function person(?Member $member): ?array
    {
        return $member === null ? null : [
            'memberId' => (int) $member->getKey(),
            'name' => MemberNames::plain($member),
            'isAi' => $member->isAiAccount(),
        ];
    }
}
