<?php

namespace App\Features\Priv8Stock\Actions;

use App\Features\Priv8Kit\KitMentions;
use App\Features\Priv8Stock\StockAccess;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockRevision;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Stock\StockWatches;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: Stock のページを保存する（MediaWiki の「変更を公開」）。保存のたびに版を1つ作り、ページに最新の本文を写す。
 *
 * - ページが無ければ作る（空の本文では作らない）
 * - 編集を始めたときの版（baseRevisionId）がもう最新でなければ編集競合（本文が同じなら競合にしない）
 * - 本文も公開範囲も変わっていなければ版を作らない（MediaWiki と同じ）
 */
class SaveStockPage
{
    public function save(Member $member, string $title, string $content, string $summary, ?int $baseRevisionId, ?string $scope): StockPage
    {
        return DB::transaction(function () use ($member, $title, $content, $summary, $baseRevisionId, $scope) {
            $page = StockPage::query()->where('title', $title)->lockForUpdate()->first();

            if ($page === null) {
                if (trim($content) === '') {
                    throw ValidationException::withMessages(['content' => '空のページは作れません。本文を書いてください。']);
                }
                $page = StockPage::query()->create([
                    'title' => $title,
                    'scope' => $scope ?? StockPage::SCOPE_MEMBERS,
                    'content' => $content,
                    'created_by' => $member->getKey(),
                ]);
                $this->addRevision($page, null, $member, $content, $summary);

                return $page;
            }

            if ($baseRevisionId !== (int) $page->latest_revision_id && $page->content !== $content) {
                throw ValidationException::withMessages([
                    'conflict' => '編集競合: あなたが編集を始めた後に、ほかの人がこのページを保存しました。'
                        .'最新の版を見て、あなたの変更を写してから、もう一度保存してください。',
                ]);
            }

            $scope ??= $page->scope;
            if ($page->content === $content && $page->scope === $scope) {
                return $page;
            }
            if ($page->scope !== $scope) {
                $page->scope = $scope;
                if ($summary === '' && $page->content === $content) {
                    $summary = $scope === StockPage::SCOPE_PUBLIC ? '公開範囲を「全体公開」にしました' : '公開範囲を「SNS の参加者だけ」にしました';
                }
            }
            $this->addRevision($page, $page->latest_revision_id, $member, $content, $summary);

            return $page;
        });
    }

    private function addRevision(StockPage $page, ?int $parentId, Member $member, string $content, string $summary): StockRevision
    {
        // priv8 SNS ツールキット: 本文で新しく @（[[利用者:id|@名前]]）した人に知らせる（保存が確定してから）
        $before = $parentId === null ? [] : KitMentions::inWikitext($page->getOriginal('content'));
        $after = KitMentions::inWikitext($content);
        DB::afterCommit(fn () => KitMentions::notify(
            $member, $before, $after, 'stock', (string) $page->title, StockTitle::url((string) $page->title),
            (string) preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]|\{\{[^}]*\}\}|\'{2,}|<[^>]+>/u', '$1', $content),
            fn (Member $m) => StockAccess::canRead($m, $page),
        ));

        $revision = StockRevision::query()->create([
            'page_id' => $page->id,
            'parent_id' => $parentId,
            'member_id' => $member->getKey(),
            'content' => $content,
            'summary' => Str::limit($summary, 495, '…'),
            'size' => strlen($content),
            'created_at' => now(),
        ]);
        $page->content = $content;
        $page->latest_revision_id = $revision->id;
        $page->updated_at = now();
        $page->save();

        // ウォッチリスト: 自分で編集したページは自動で入れ、ウォッチしているほかの人に知らせる（App\Features\Priv8Stock\StockWatches）
        StockWatches::watch($member, (string) $page->title);
        DB::afterCommit(fn () => StockWatches::notify($member, $page, $revision));

        return $revision;
    }
}
