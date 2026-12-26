<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Kit\KitAudience;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Site\Lend\LendAccess;
use App\Site\Lend\LendItem;
use App\Site\Lend\LendKitSource;
use App\Site\Lend\LendNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * priv8: アプリの作り方のスキル（.agents/skills/openpne-app）の見本「かしかり」が、いまのコードで動くこと。
 * 見本はどこにも登録していないので、ここで読み込んで動かす。だれに見えるかの決まり（KitAudience）も、これで確かめる。
 */
class ExampleAppTest extends TestCase
{
    use RefreshDatabase {
        beginDatabaseTransaction as private beginRefreshed;
    }

    private Member $owner;

    private Member $friend;

    private Member $mate;

    private Member $other;

    private Group $camp;

    /**
     * 見本の表を作る。MySQL と MariaDB は、表を作るとそこまでを確定させ、試験の巻き戻しが効かなくなる。
     * そのため巻き戻しを始める前に作り、巻き戻したあとで消す。SQLite は、表ごと巻き戻る
     */
    public function beginDatabaseTransaction(): void
    {
        $tables = require base_path('.agents/skills/openpne-app/example/database/migrations/2027_01_01_000001_create_site_lend_tables.php');
        if (DB::getDriverName() === 'sqlite') {
            $this->beginRefreshed();
            $tables->up();

            return;
        }
        $tables->down();
        $tables->up();
        $this->beginRefreshed();
        $this->beforeApplicationDestroyed(fn () => $tables->down());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $example = base_path('.agents/skills/openpne-app/example');
        foreach (['LendItem', 'LendRequest', 'LendAccess', 'LendPhoto', 'LendKitSource', 'LendNotice', 'LendController'] as $class) {
            // 見本を写して使っているサイトでは、写したほうを確かめる
            if (! class_exists("App\\Site\\Lend\\{$class}")) {
                require_once "{$example}/app/Site/Lend/{$class}.php";
            }
        }
        if (! Route::has('site.lend.index')) {
            Route::middleware('web')->group("{$example}/routes/site.php");
            Route::getRoutes()->refreshNameLookups();
        }

        Member::factory()->create();
        [$this->owner, $this->friend, $this->mate, $this->other] = Member::factory()->count(4)->create();
        foreach ([[$this->owner, $this->friend], [$this->friend, $this->owner]] as [$a, $b]) {
            DB::table('friendships')->insert(['member_id' => $a->id, 'friend_id' => $b->id, 'created_at' => now()]);
        }
        $this->camp = Group::factory()->create(['name' => 'キャンプ部']);
        foreach ([$this->owner, $this->mate] as $member) {
            GroupMember::factory()->create(['group_id' => $this->camp->id, 'member_id' => $member->id]);
        }
    }

    private function item(string $audience = KitAudience::MEMBERS): LendItem
    {
        return LendItem::query()->create([
            'owner_id' => $this->owner->id, 'audience' => $audience, 'title' => 'テント',
            'group_id' => $audience === KitAudience::GROUP ? $this->camp->id : null,
        ]);
    }

    public function test_the_audience_follows_friends_groups_and_blocks(): void
    {
        $sees = [
            KitAudience::MEMBERS => ['owner', 'friend', 'mate', 'other'],
            KitAudience::FRIENDS => ['owner', 'friend'],
            KitAudience::GROUP => ['owner', 'mate'],
            KitAudience::PRIVATE => ['owner'],
        ];
        $check = function (array $sees): void {
            foreach ($sees as $audience => $names) {
                $item = LendItem::query()->where('audience', $audience)->firstOrFail();
                foreach (['owner', 'friend', 'mate', 'other'] as $name) {
                    $expected = in_array($name, $names, true);
                    $this->assertSame($expected, LendAccess::canView($this->{$name}, $item), "{$audience} を {$name} が見る");
                    // 一覧と 1 件の答えが食い違わない
                    $this->assertSame($expected, LendAccess::visible($this->{$name})->whereKey($item->id)->exists(), "{$audience} が {$name} の一覧に出る");
                }
            }
        };
        array_map($this->item(...), KitAudience::ALL);
        $check($sees);

        // 持ち主がブロックした人には、フレンドでも、同じグループでも見えない
        foreach ([$this->friend, $this->mate, $this->other] as $member) {
            DB::table('member_blocks')->insert(['blocker_id' => $this->owner->id, 'blocked_id' => $member->id, 'created_at' => now()]);
        }
        $check(array_fill_keys(KitAudience::ALL, ['owner']));
    }

    public function test_the_pages_draw_and_what_a_viewer_may_not_see_is_not_found(): void
    {
        $this->owner->update(['name' => 'さくら']);
        $item = $this->item(KitAudience::FRIENDS);
        $this->actingAs($this->friend)->get('/lend')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('site/lend/index', false)->has('items', 1)->where('items.0.owner.name', 'さくら'));
        $this->actingAs($this->friend)->get("/lend/{$item->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('site/lend/show', false)->where('canAsk', true)->where('isOwner', false));

        $this->actingAs($this->other)->get('/lend')->assertInertia(fn (AssertableInertia $page) => $page->has('items', 0));
        $this->actingAs($this->other)->get("/lend/{$item->id}")->assertNotFound();
        $this->actingAs($this->other)->post("/lend/{$item->id}/ask")->assertNotFound();
        $this->actingAs($this->friend)->post("/lend/{$item->id}/delete")->assertForbidden();
    }

    public function test_asking_lending_and_returning(): void
    {
        Notification::fake();
        $item = $this->item();
        $this->actingAs($this->other)->post("/lend/{$item->id}/ask")->assertRedirect("/lend/{$item->id}");
        $this->actingAs($this->friend)->post("/lend/{$item->id}/ask");
        Notification::assertSentTo($this->owner, LendNotice::class, fn (LendNotice $n) => str_contains($n->toArray($this->owner)['title'], '借りたい'));

        $this->actingAs($this->owner)->post("/lend/{$item->id}/lend", ['member' => $this->mate->id])->assertStatus(409); // 手を挙げていない
        $this->actingAs($this->owner)->post("/lend/{$item->id}/lend", ['member' => $this->friend->id])->assertRedirect();
        Notification::assertSentTo($this->friend, LendNotice::class);
        $this->actingAs($this->owner)->post("/lend/{$item->id}/lend", ['member' => $this->other->id])->assertStatus(409); // もう貸した

        // だれに貸したかは、持ち主と本人だけ
        $this->actingAs($this->friend)->get("/lend/{$item->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('item.borrower.id', $this->friend->id));
        $this->actingAs($this->other)->get("/lend/{$item->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('item.lent', true)->where('item.borrower', null));

        $this->actingAs($this->owner)->post("/lend/{$item->id}/returned");
        $this->assertFalse($item->refresh()->isLent());
    }

    public function test_who_can_no_longer_see_the_thing_no_longer_asks(): void
    {
        Notification::fake();
        $item = $this->item();
        $this->actingAs($this->other)->post("/lend/{$item->id}/ask");
        $item->update(['audience' => KitAudience::FRIENDS]);
        $this->actingAs($this->owner)->get("/lend/{$item->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('requests', []));
        $this->actingAs($this->owner)->post("/lend/{$item->id}/lend", ['member' => $this->other->id])->assertStatus(409);
    }

    public function test_a_photo_opens_only_to_those_who_see_the_thing(): void
    {
        $this->actingAs($this->owner)->post('/lend', [
            'title' => 'ランタン', 'audience' => KitAudience::GROUP, 'groupId' => $this->camp->id, 'photo' => UploadedFile::fake()->image('a.png', 20, 20),
        ])->assertSessionHasNoErrors();
        $item = LendItem::query()->firstOrFail();
        $url = app(LendKitSource::class)->cards($this->mate, [$item->id])[$item->id]->imageUrl;
        $this->actingAs($this->mate)->get($url)->assertOk();
        $this->actingAs($this->other)->get($url)->assertNotFound();

        // 自分の入っていないグループには出せない
        $this->actingAs($this->friend)->post('/lend', ['title' => 'x', 'audience' => KitAudience::GROUP, 'groupId' => $this->camp->id])->assertSessionHasErrors('groupId');
    }

    public function test_the_card_says_what_the_viewer_can_do(): void
    {
        $source = app(LendKitSource::class);
        $item = $this->item(KitAudience::GROUP);
        $this->assertSame($item->id, $source->idOf("/lend/{$item->id}"));
        $this->assertSame('借りたい', $source->ofGroup($this->mate, $this->camp)[0]->action['label']);
        $this->assertSame('自分の物', $source->byMember($this->owner, $this->owner)[0]->action['label']);
        $this->assertSame([], $source->byMember($this->friend, $this->owner));
        $this->assertSame([], $source->cards($this->other, [$item->id]));
    }

    public function test_スキルが挙げているファイルは、いまもある(): void
    {
        $missing = [];
        foreach (glob(base_path('.agents/skills/openpne-app/{SKILL.md,references/*.md}'), GLOB_BRACE) as $doc) {
            preg_match_all('~`((?:app|config|docs|resources|routes|tests)/[\w./-]+\.\w+)`~', file_get_contents($doc), $m);
            foreach (array_unique($m[1]) as $path) {
                // 「これから作るもの」として挙げている、見本のアプリのファイルは除く
                if (! file_exists(base_path($path)) && ! preg_match('~/(?:lend|Lend|Site/)~', $path)) {
                    $missing[] = basename($doc).': '.$path;
                }
            }
        }
        $this->assertSame([], $missing);
    }
}
