<?php

declare(strict_types=1);

namespace App\Features\Priv8Stock\Mcp;

use App\Features\Priv8Stock\Actions\MoveStockPage;
use App\Features\Priv8Stock\StockAccess;
use App\Features\Priv8Stock\StockTitle;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** priv8: Stock のページの名前を変える（移す、priv8-mcp）。画面と同じ MoveStockPage で、履歴とウォッチは新しい名前へ移る。 */
#[Name('move-stock-page')]
#[Title('Rename a Stock page')]
#[Description('Move a Stock page to a new title, as yourself. Its history and watchers move with it. By default the old title is left as a redirect to the new one, so links keep working. Titles of special pages and of group pages cannot be used.')]
class MoveStockPageTool extends StockTool
{
    public function handle(Request $request, MoveStockPage $mover): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        if (! StockAccess::canEdit($member)) {
            return Response::error('You may not edit Stock.');
        }
        $validated = Validator::make($request->only(['from', 'to', 'reason', 'leave_redirect']), [
            'from' => ['required', 'string', 'max:255'],
            'to' => ['required', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:300'],
            'leave_redirect' => ['sometimes', 'boolean'],
        ])->validate();
        $page = StockAccess::readable($member)->where('title', StockTitle::normalize(str_replace('_', ' ', (string) $validated['from'])))->first();
        if ($page === null) {
            return $this->refused();
        }
        $to = MoveStockPage::target((string) $validated['to']);

        $moved = $mover($member, $page, $to, trim((string) ($validated['reason'] ?? '')), (bool) ($validated['leave_redirect'] ?? true));

        return Response::structured(['page' => self::summary($moved) + ['movedFrom' => (string) $page->title]]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->required()->description('The page to move, by its title.'),
            'to' => $schema->string()->required()->description('The new title.'),
            'reason' => $schema->string()->description('Why, kept in the history. At most 300 characters.'),
            'leave_redirect' => $schema->boolean()->description('Leave the old title as a redirect (default true).'),
        ];
    }
}
