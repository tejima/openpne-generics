<?php

declare(strict_types=1);

namespace App\Features\Priv8Stock\Mcp;

use App\Features\Priv8Stock\Actions\SaveStockPage;
use App\Features\Priv8Stock\StockAccess;
use App\Features\Priv8Stock\StockTitle;
use App\Rules\MaxBytes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('save-stock-page')]
#[Title('Create or edit a Stock page')]
#[Description('Write a Stock page as yourself, in wikitext (MediaWiki markup). A title that does not exist yet makes a new page, readable by signed-in members. To replace an existing page, pass the revisionId read-stock-page gave you; if someone saved the page since, nothing is written and you are told so. mode append adds your text after the current text and needs no revisionId. Every save is kept in the page history under your name, and members watching the page are notified. A page whose visibility is public can be read without signing in; the page 「公開ページの一覧」 decides which ones are, and you cannot add to it. To mention a member write [[利用者:ID|@name]].')]
class SaveStockPageTool extends StockTool
{
    private const CONTENT_MAX_BYTES = 200_000;

    /** 画面の保存（StockController::save）と同じ上限 */
    private const PAGE_MAX_CHARS = 2_000_000;

    public function handle(Request $request, SaveStockPage $save): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }

        /** @var array{title: string, content: string, mode?: string|null, revision_id?: int|null, summary?: string|null} $validated */
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string', new MaxBytes(self::CONTENT_MAX_BYTES)],
            'mode' => ['nullable', 'string', Rule::in(['replace', 'append'])],
            'revision_id' => ['nullable', 'integer', 'min:1'],
            'summary' => ['nullable', 'string', 'max:500'],
        ]);
        $title = StockTitle::normalize($validated['title']);
        if (! StockTitle::isValid($title) || StockTitle::isSpecial($title)) {
            throw ValidationException::withMessages(['title' => ['This title cannot be used for a page.']]);
        }

        $content = rtrim(str_replace(["\r\n", "\r"], "\n", $validated['content']));
        $page = StockAccess::readable($member)->where('title', $title)->first();
        $base = isset($validated['revision_id']) ? (int) $validated['revision_id'] : null;
        if ($page !== null && ($validated['mode'] ?? 'replace') === 'append') {
            $base = (int) $page->latest_revision_id;
            $content = rtrim((string) $page->content)."\n\n".ltrim($content, "\n");
            if (mb_strlen($content) > self::PAGE_MAX_CHARS) {
                throw ValidationException::withMessages(['content' => ['The page would grow past its size limit.']]);
            }
        } elseif ($page !== null && $base === null) {
            return Response::error('Not saved: this page already exists. Read it with read-stock-page and pass its revisionId as revision_id, or use mode append.');
        }

        try {
            $saved = $save->save($member, $title, $content, trim((string) ($validated['summary'] ?? '')), $base);
        } catch (ValidationException $e) {
            if (array_key_exists('publish', $e->errors())) {
                return Response::error('Not saved: this edit of the list of public pages would let anyone on the internet read more pages. Only a person may do that: ask them to press 「外部に公開する」 at the bottom of the page. You may take pages off the list.');
            }
            if (! array_key_exists('conflict', $e->errors())) {
                throw $e;
            }

            return Response::error('Not saved: someone saved this page after the revision you read. Read it again with read-stock-page and redo your change on top of theirs.');
        }

        return Response::structured(['page' => self::summary($saved) + ['revisionId' => (int) $saved->latest_revision_id, 'created' => $page === null]]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->required()->description('The page title. A new title makes a new page.'),
            'content' => $schema->string()->required()->description('Wikitext: == headings ==, * lists, \'\'\'bold\'\'\', [[Page title]] links, [[カテゴリ:Name]] categories. At most '.self::CONTENT_MAX_BYTES.' bytes.'),
            'mode' => $schema->string()->enum(['replace', 'append'])->default('replace')
                ->description('replace: content becomes the whole page. append: content is added after the current text.'),
            'revision_id' => $schema->integer()->min(1)->description('The revisionId you read. Needed to replace an existing page.'),
            'summary' => $schema->string()->description('One line saying what you changed, shown in the page history.'),
        ];
    }
}
