<?php

namespace App\Features\Priv8Stock\Actions;

use App\Features\Priv8Stock\StockGroupPages;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockPublicList;
use App\Features\Priv8Stock\StockRevision;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Stock\StockWatches;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: Stock のページの移動（MediaWiki の Special:MovePage。2026-12-20 提案 2）。
 *
 * 題を変え、履歴はそのまま新しい名前に付いていく。移動したことを版として残す（中身は同じ）。
 * 旧名には「#REDIRECT [[新しい名前]]」の転送ページを残せる（Stock の指針：外から張られたリンクのため、残すのが決まり）。
 */
class MoveStockPage
{
    /** 移す先の名前を直し、使えない名前（特別ページ・グループのページの名前）なら断る（画面と MCP の move-stock-page） */
    public static function target(string $raw): string
    {
        $to = StockTitle::normalize(str_replace('_', ' ', $raw));
        if (! StockTitle::isValid($to) || StockTitle::isSpecial($to)) {
            throw ValidationException::withMessages(['to' => 'このページ名は使えません。']);
        }
        // グループと同じ名前は、そのグループのページのために取ってある（App\Features\Priv8Stock\StockGroupPages）
        if (($group = StockGroupPages::groupFor($to)) !== null) {
            throw ValidationException::withMessages(['to' => "「{$to}」はグループ「{$group->name}」のページの名前です。ほかのページには使えません。"]);
        }

        return $to;
    }

    public function __invoke(Member $member, StockPage $page, string $to, string $reason, bool $leaveRedirect): StockPage
    {
        return DB::transaction(function () use ($member, $page, $to, $reason, $leaveRedirect) {
            $fresh = StockPage::query()->whereKey($page->id)->lockForUpdate()->firstOrFail();
            $from = (string) $fresh->title;
            if ($to === $from) {
                throw ValidationException::withMessages(['to' => '今と同じ名前です。']);
            }
            // 一覧の名前が変わると、公開しているページが全部非公開になる。ほかのページが一覧になると、思わぬページが公開になる
            if (StockPublicList::isList($from) || StockPublicList::isList($to)) {
                throw ValidationException::withMessages(['to' => '「'.StockPublicList::TITLE.'」は、公開するページを決めるための名前です。変えたり、ほかのページに使ったりできません。']);
            }
            if (StockPage::query()->where('title', $to)->exists()) {
                throw ValidationException::withMessages(['to' => "「{$to}」というページがもうあります。先にそのページを消すか、別の名前にしてください。"]);
            }
            $summary = Str::limit("「{$from}」を「{$to}」へ移動".($reason !== '' ? "：{$reason}" : ''), 495, '…');

            $fresh->title = $to;
            $this->revision($fresh, $member, (string) $fresh->content, $summary);
            // 新しい名前が前から一覧に載っていても、それでは公開にしない。公開していたページなら、一覧の行も新しい名前にする
            StockPublicList::forget($member, $to);
            StockPublicList::follow($member, $from, $to);
            // ウォッチリスト: 旧名をウォッチしていた人は、新しい名前もウォッチする（MediaWiki と同じ）
            StockWatches::follow($from, $to);

            if ($leaveRedirect) {
                $redirect = StockPage::query()->create([
                    'title' => $from,
                    'content' => "#REDIRECT [[{$to}]]",
                    'created_by' => $member->getKey(),
                ]);
                $this->revision($redirect, $member, "#REDIRECT [[{$to}]]", $summary, null);
            }

            return $fresh;
        });
    }

    private function revision(StockPage $page, Member $member, string $content, string $summary, ?int $parent = -1): void
    {
        $revision = StockRevision::query()->create([
            'page_id' => $page->id,
            'parent_id' => $parent === -1 ? $page->latest_revision_id : $parent,
            'member_id' => $member->getKey(),
            'content' => $content,
            'summary' => $summary,
            'size' => strlen($content),
            'created_at' => now(),
        ]);
        $page->content = $content;
        $page->latest_revision_id = $revision->id;
        $page->updated_at = now();
        $page->save();
    }
}
