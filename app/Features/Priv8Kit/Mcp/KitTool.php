<?php

declare(strict_types=1);

namespace App\Features\Priv8Kit\Mcp;

use App\Features\Priv8MemberNames\MemberNames;
use App\Mcp\McpAbilities;
use App\Mcp\Tools\McpTool;
use App\Models\Member;
use Laravel\Mcp\Response;

/**
 * priv8: Stock・Form・Map・チケットを MCP から使う道具の土台（kit-mcp）。見える範囲・書ける範囲は画面と同じ
 * StockAccess・FormAccess・MapAccess・TicketAccess で決まり、見えないものは「ない」と答える。
 * それぞれの機能を config/priv8.php で切ると、その機能の道具だけが出なくなる。
 */
abstract class KitTool extends McpTool
{
    /** config/priv8.php の、機能の入切の名前 */
    protected const FEATURE = '';

    protected function hasSomethingToOffer(): bool
    {
        return (bool) config('priv8.'.static::FEATURE);
    }

    /** 書けない鍵なら、その断り */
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
