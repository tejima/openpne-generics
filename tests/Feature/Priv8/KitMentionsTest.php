<?php

namespace Tests\Feature\Priv8;

use App\Features\Block\BlockLookup;
use App\Features\Notifications\Serializers\NotificationFeedSerializer;
use App\Features\Priv8Kit\KitMentionNotification;
use App\Features\Priv8Kit\KitMentions;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** priv8 SNS ツールキット: ジェネリックアプリの本文の @ を知らせる（提案 1、2026-12-20） */
class KitMentionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.group_tags' => true, 'priv8.stock' => true, 'priv8.maps' => true]);
    }

    private function mentions(Member $m): array
    {
        return $m->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? null) === KitMentionNotification::KIND)->map(fn ($n) => [$n->data['app'], $n->data['url']])->values()->all();
    }

    public function test_finding_mentions_in_each_way_of_writing(): void
    {
        $this->assertSame([5], KitMentions::inWikitext('こんにちは [[利用者:5|@花子]] と [[利用者:abc]]'));
        $ann = Member::factory()->create(['name' => '佐藤']);
        $ken = Member::factory()->create(['name' => '佐藤 健太']);
        $this->assertSame([$ken->id, $ann->id], KitMentions::inPlainText('@佐藤 健太 さんと @佐藤 さんへ'));
    }

    public function test_a_stock_page_notifies_only_newly_mentioned_readers(): void
    {
        $author = Member::factory()->create();
        $reader = Member::factory()->create(['name' => 'Reader']);
        $blocked = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocked->id, 'blocked_id' => $author->id, 'created_at' => now()]);
        $url = StockTitle::url('計画');
        $text = fn (array $ids): string => implode(' ', array_map(fn ($id) => "[[利用者:{$id}|@x]]", $ids));

        $this->actingAs($author)->post($url, ['content' => $text([$reader->id, $blocked->id, $author->id]), 'summary' => ''])->assertRedirect();
        $base = StockPage::query()->where('title', '計画')->value('latest_revision_id');
        $this->actingAs($author)->post($url, ['content' => $text([$reader->id]).' 追記', 'summary' => '', 'baseRevisionId' => $base])->assertRedirect();

        $this->assertSame([['stock', $url]], $this->mentions($reader));
        $this->assertSame([], $this->mentions($blocked));
        $this->assertSame([], $this->mentions($author));
        $this->assertFalse(BlockLookup::hasAnyBlockBetween($reader, $author));
    }

    public function test_a_stock_save_notifies_and_the_feed_opens_the_page(): void
    {
        $author = Member::factory()->create();
        $reader = Member::factory()->create();
        $this->actingAs($author)->post(StockTitle::url('Center Camp'), ['content' => "[[利用者:{$reader->id}|@r]] 当番お願いします", 'summary' => ''])->assertRedirect();

        $this->assertSame([['stock', StockTitle::url('Center Camp')]], $this->mentions($reader));
        $row = $reader->notifications()->first();
        $this->assertSame(StockTitle::url('Center Camp'), NotificationFeedSerializer::targetUrl($row));
    }

    public function test_a_map_note_notifies_a_typed_mention(): void
    {
        $author = Member::factory()->create();
        $reader = Member::factory()->create(['name' => '花子']);
        $this->actingAs($author)->post('/map/create', ['title' => '会場'])->assertRedirect();
        $map = Map::query()->latest('id')->firstOrFail();

        $id = $this->actingAs($author)->postJson("/map/{$map->id}/notes", ['lat' => 35, 'lng' => 139, 'body' => '@花子 ここに発電機'])->assertCreated()->json('note.id');

        $this->assertSame([['map', "/map/{$map->id}?note={$id}"]], $this->mentions($reader));
    }
}
