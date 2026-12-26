<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp;

use App\Features\Priv8SnsMcp\Tools\DeleteDiaryTool;
use App\Features\Priv8SnsMcp\Tools\JoinGroupTool;
use App\Features\Priv8SnsMcp\Tools\LeaveGroupTool;
use App\Features\Priv8SnsMcp\Tools\ListFriendsTool;
use Laravel\Mcp\Server\Tool;

/** priv8: OpenPneServer に足す、SNS 本体の、上流にまだ無い道具の一覧（priv8-mcp）。上流に同じものができたら消す。設定 priv8.sns_mcp がオフなら空 */
final class SnsTools
{
    /** @var list<class-string<Tool>> */
    public const ALL = [
        JoinGroupTool::class,
        LeaveGroupTool::class,
        ListFriendsTool::class,
        DeleteDiaryTool::class,
    ];

    /** @return list<class-string<Tool>> */
    public static function enabled(): array
    {
        return config('priv8.sns_mcp') ? self::ALL : [];
    }
}
