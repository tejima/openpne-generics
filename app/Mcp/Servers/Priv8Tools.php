<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Features\Priv8Flow\Mcp\PostTalkMessageWithChoicesTool;
use App\Features\Priv8Kit\Mcp\KitTools;
use App\Features\Priv8Manager\Mcp\ProposeChangeTool;
use App\Features\Priv8SnsMcp\SnsTools;
use App\Mcp\Tools\PostTalkMessageTool;
use Laravel\Mcp\Server\Tool;

/** priv8: 上流の MCP の道具の一覧に足すもの。それぞれの機能の入切（config/priv8.php）は、道具と各一覧の側で見る。 */
final class Priv8Tools
{
    /**
     * @param  array<int, class-string<Tool>>  $tools
     * @return list<class-string<Tool>>
     */
    public static function added(array $tools): array
    {
        return [
            // post-talk-message は、選択肢のボタンを付けられるものに差し替える（priv8-flow-choices）
            ...array_map(fn (string $tool): string => $tool === PostTalkMessageTool::class ? PostTalkMessageWithChoicesTool::class : $tool, $tools),
            ...KitTools::enabled(),
            ...SnsTools::enabled(),
            ProposeChangeTool::class,
        ];
    }
}
