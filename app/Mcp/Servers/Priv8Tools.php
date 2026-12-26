<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Features\Priv8Flow\Mcp\PostTalkMessageWithChoicesTool;
use App\Features\Priv8Kit\Mcp\KitTools;
use App\Features\Priv8Manager\Mcp\ProposeChangeTool;
use App\Features\Priv8SnsMcp\SnsTools;
use App\Mcp\Tools\PostTalkMessageTool;

/** priv8: 上流の MCP の道具の一覧に足すもの。それぞれの機能の入切（config/priv8.php）は、道具と各一覧の側で見る。 */
final class Priv8Tools
{
    /**
     * 一覧には、名前のほかに、作ってあるものや検索にまとめた束（鍵が ToolSearch）も入る。鍵とそれらはそのまま残す。
     *
     * @param  array<int|string, mixed>  $tools
     * @return array<int|string, mixed>
     */
    public static function added(array $tools): array
    {
        return [
            // post-talk-message は、選択肢のボタンを付けられるものに差し替える（priv8-flow-choices）
            ...array_map(fn (mixed $tool): mixed => $tool === PostTalkMessageTool::class ? PostTalkMessageWithChoicesTool::class : $tool, $tools),
            ...KitTools::enabled(),
            ...SnsTools::enabled(),
            ProposeChangeTool::class,
        ];
    }
}
