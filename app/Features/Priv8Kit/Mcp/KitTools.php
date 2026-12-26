<?php

declare(strict_types=1);

namespace App\Features\Priv8Kit\Mcp;

use App\Features\Priv8Flow\Mcp\SearchTalkTool;
use App\Features\Priv8Forms\Mcp\AnswerFormTool;
use App\Features\Priv8Forms\Mcp\ListFormsTool;
use App\Features\Priv8Forms\Mcp\ReadFormResultsTool;
use App\Features\Priv8Forms\Mcp\ReadFormTool;
use App\Features\Priv8Forms\Mcp\SaveFormTool;
use App\Features\Priv8Forms\Mcp\SetFormStatusTool;
use App\Features\Priv8Maps\Mcp\CreateMapTool;
use App\Features\Priv8Maps\Mcp\DeleteMapFeatureTool;
use App\Features\Priv8Maps\Mcp\ListMapNotesTool;
use App\Features\Priv8Maps\Mcp\ListMapsTool;
use App\Features\Priv8Maps\Mcp\PostMapNoteTool;
use App\Features\Priv8Maps\Mcp\ReadMapTool;
use App\Features\Priv8Maps\Mcp\ReplyMapNoteTool;
use App\Features\Priv8Maps\Mcp\ResolveMapNoteTool;
use App\Features\Priv8Maps\Mcp\SaveMapFeatureTool;
use App\Features\Priv8Stock\Mcp\ListStockPagesTool;
use App\Features\Priv8Stock\Mcp\MoveStockPageTool;
use App\Features\Priv8Stock\Mcp\ReadStockPageTool;
use App\Features\Priv8Stock\Mcp\SaveStockPageTool;
use App\Features\Priv8Tickets\Mcp\ListMyTicketsTool;
use App\Features\Priv8Tickets\Mcp\ListTicketEventsTool;
use App\Features\Priv8Tickets\Mcp\ReadTicketEventTool;
use Laravel\Mcp\Server\Tool;

/** priv8: OpenPneServer に足す、Stock・Form・Map・チケットの道具の一覧（kit-mcp）。設定 priv8.kit_mcp がオフなら空 */
final class KitTools
{
    /** @var list<class-string<Tool>> */
    public const ALL = [
        ListStockPagesTool::class,
        ReadStockPageTool::class,
        SaveStockPageTool::class,
        ListFormsTool::class,
        ReadFormTool::class,
        AnswerFormTool::class,
        ReadFormResultsTool::class,
        ListMapsTool::class,
        ReadMapTool::class,
        ListMapNotesTool::class,
        PostMapNoteTool::class,
        ReplyMapNoteTool::class,
        ListTicketEventsTool::class,
        ReadTicketEventTool::class,
        ListMyTicketsTool::class,
        // priv8-mcp（2026-12-25）: 画面でできる操作の残り
        MoveStockPageTool::class,
        SaveFormTool::class,
        SetFormStatusTool::class,
        CreateMapTool::class,
        SaveMapFeatureTool::class,
        DeleteMapFeatureTool::class,
        ResolveMapNoteTool::class,
        SearchTalkTool::class,
    ];

    /** @return list<class-string<Tool>> */
    public static function enabled(): array
    {
        return config('priv8.kit_mcp') ? self::ALL : [];
    }
}
