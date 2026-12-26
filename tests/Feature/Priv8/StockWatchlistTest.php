<?php

namespace Tests\Feature\Priv8;

use App\Features\Notifications\Serializers\NotificationFeedSerializer;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Stock\StockWatches;
use App\Features\Priv8Stock\StockWatchNotification;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: Stock のウォッチリスト（App\Features\Priv8Stock\StockWatches、priv8-stock-features の (2)）。 */
class StockWatchlistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.stock' => true]);
    }

    private function save(Member $member, string $title, string $content, string $summary = ''): TestResponse
    {
        $page = StockPage::query()->where('title', StockTitle::normalize($title))->first();

        return $this->actingAs($member)->post(StockTitle::url($title), [
            'content' => $content,
            'summary' => $summary,
            'baseRevisionId' => $page?->latest_revision_id,
        ]);
    }

    private function watchNotices(Member $member)
    {
        return $member->notifications()->where('data->kind', StockWatchNotification::KIND)->get();
    }

    public function test_the_star_adds_and_removes_a_page_even_before_it_exists(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->from(StockTitle::url('Fire Team'))
            ->post(route('priv8.stock.watch'), ['title' => 'fire_Team', 'watch' => true])
            ->assertRedirect(StockTitle::url('Fire Team'));
        $this->assertTrue(StockWatches::isWatching($member, 'Fire Team'));
        // ページとノートは組
        $this->assertTrue(StockWatches::isWatching($member, 'ノート:Fire Team'));

        $this->actingAs($member)->get(StockTitle::url('Fire Team'))->assertNotFound()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('page.watched', true));

        $this->actingAs($member)->post(route('priv8.stock.watch'), ['title' => 'ノート:Fire Team', 'watch' => false]);
        $this->assertFalse(StockWatches::isWatching($member, 'Fire Team'));

        $this->post(route('priv8.stock.watch'), ['title' => 'X', 'watch' => true])->assertRedirect();
        auth()->logout();
        $this->post(route('priv8.stock.watch'), ['title' => 'X', 'watch' => true])->assertRedirect(route('login'));
    }

    public function test_editing_watches_and_others_edits_notify_once_until_read(): void
    {
        $writer = Member::factory()->create();
        $other = Member::factory()->create();

        $this->save($writer, '湖畔の会場', '電車で行く', '新規作成');
        // 自分で作ったページは自動でウォッチに入る。自分の編集では通知しない
        $this->assertTrue(StockWatches::isWatching($writer, '湖畔の会場'));
        $this->assertCount(0, $this->watchNotices($writer));

        $this->save($other, '湖畔の会場', '車で行く', '車に直した');
        $notices = $this->watchNotices($writer);
        $this->assertCount(1, $notices);
        $this->assertSame('湖畔の会場', $notices[0]->data['title']);
        $this->assertSame('車に直した', $notices[0]->data['summary']);
        $this->assertFalse($notices[0]->data['created']);
        $page = StockPage::query()->where('title', '湖畔の会場')->firstOrFail();
        $this->assertSame(StockTitle::url('湖畔の会場').'?diff='.$page->latest_revision_id.'&oldid='.$page->revisions()->orderBy('id')->value('id'), $notices[0]->data['url']);
        $this->assertSame($notices[0]->data['url'], NotificationFeedSerializer::targetUrl($notices[0]));

        // 読むまでは重ねて送らない
        $this->save($other, '湖畔の会場', 'バスで行く');
        $this->assertCount(1, $this->watchNotices($writer));

        $notices[0]->markAsRead();
        $this->save($other, ' ノート:湖畔の会場', '行き方を相談したい');
        $this->assertCount(2, $this->watchNotices($writer->fresh()));
        // 直した人も、そのページ（ノートと組）をウォッチに入れている
        $this->assertTrue(StockWatches::isWatching($other, '湖畔の会場'));
    }

    public function test_the_watchlist_shows_changes_to_watched_pages_only(): void
    {
        $writer = Member::factory()->create();
        $reader = Member::factory()->create();
        $this->save($writer, 'Fire Team', '火の係');
        $this->save($writer, 'Center Camp', '真ん中');
        StockWatches::watch($reader, 'Fire Team');
        StockWatches::watch($reader, 'まだ無いページ');

        auth()->logout();
        $this->get(StockTitle::url('特別:ウォッチリスト'))->assertRedirect(route('login'));

        $this->actingAs($reader)->get(StockTitle::url('特別:ウォッチリスト'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/recent-changes')
                ->has('changes', 1)
                ->where('changes.0.title', 'Fire Team')
                ->has('watchlist', 2)
                ->where('watchlist.0.title', 'Fire Team')
                ->where('watchlist.0.exists', true)
                ->where('watchlist.1.exists', false));

        $this->actingAs($reader)->get(StockTitle::url('特別:最近の更新'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('changes', 2)->where('watchlist', null));
    }

    public function test_moving_a_page_carries_its_watchers(): void
    {
        $writer = Member::factory()->create();
        $reader = Member::factory()->create();
        $this->save($writer, '火の係', 'メモ');
        StockWatches::watch($reader, '火の係');

        $this->actingAs($writer)->post(route('priv8.stock.move'), ['from' => '火の係', 'to' => 'Fire Team', 'leaveRedirect' => true])
            ->assertRedirect(StockTitle::url('Fire Team'));

        $this->assertTrue(StockWatches::isWatching($reader, 'Fire Team'));
        $this->assertTrue(StockWatches::isWatching($reader, '火の係'));
    }
}
