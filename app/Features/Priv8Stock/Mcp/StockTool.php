<?php

declare(strict_types=1);

namespace App\Features\Priv8Stock\Mcp;

use App\Features\Priv8Kit\Mcp\KitTool;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockPublicList;
use App\Features\Priv8Stock\StockTitle;

/** priv8: Stock を MCP から使う道具の土台（kit-mcp）。 */
abstract class StockTool extends KitTool
{
    protected const FEATURE = 'stock';

    protected const REFUSED = 'No such Stock page — or it is not yours to read.';

    /** @return array<string, mixed> */
    protected static function summary(StockPage $page): array
    {
        return [
            'title' => (string) $page->title,
            'visibility' => StockPublicList::isPublic($page) ? 'public' : 'members',
            'bytes' => strlen((string) $page->content),
            'updatedAt' => $page->updated_at?->toIso8601String(),
            'url' => url(StockTitle::url((string) $page->title)),
        ];
    }
}
