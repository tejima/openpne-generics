<?php

namespace Tests\Feature\Priv8;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\Priv8Blueprint\Blueprint;
use App\Features\Priv8Blueprint\BlueprintTalk;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Reader\ManagerRead;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** 見取り図（章 day3）: 紹介文を渡すと、管理人が管理人室で一つずつ勧め、オーナーがよいと言ったものだけができる */
class BlueprintTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = "みずおと井戸の会は、村に井戸を贈る会です。\n活動報告会は 2027 年 1 月 24 日（日）14 時から。";

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.blueprint' => true, 'priv8.manager_look' => true, 'priv8.secret_room' => true, 'priv8.manager_ask' => true, 'priv8.basic_pages' => true,
            'app.url' => 'http://localhost', 'priv8.ai_manager' => true, 'priv8.manager_room' => true, 'priv8.manager_power' => false, 'priv8.manager_apps' => true]);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->owner = Member::factory()->create(['admin_granted_at' => now()]);
        app(CreateAiAccount::class)($this->owner, ManagerDesk::NAME);
    }

    /** @return array<string, mixed> */
    private function draw(?array $items = null, ?Member $by = null): array
    {
        Artisan::call('priv8:kit:make', ['kind' => 'blueprint', 'spec' => json_encode(['title' => '井戸の会', 'source' => self::SOURCE, 'missing' => ['会費'], 'items' => $items ?? [
            ['kind' => 'event', 'group' => 'お知らせ', 'title' => '活動報告会', 'date' => '2027-01-24', 'time' => '14:00', 'place' => '市民センター', 'from' => '活動報告会は 2027年1月24日'],
            ['kind' => 'topic', 'group' => 'お知らせ', 'title' => 'ようこそ', 'content' => '村に井戸を贈る会です。', 'from' => '会員は千人です'],
            ['kind' => 'group', 'name' => 'お知らせ', 'everyone' => true, 'from' => null],
            ['kind' => 'group', 'name' => '事務局', 'secret' => true, 'from' => null],
            ['kind' => 'name', 'value' => 'みずおと井戸の会', 'from' => 'みずおと井戸の会'],
            ['kind' => 'name', 'value' => '二つめの名前'],
            ['kind' => 'event', 'group' => 'お知らせ', 'title' => '日にちの無い会', 'date' => '来月'],
            ['kind' => 'rocket'],
        ]], JSON_UNESCAPED_UNICODE), '--by' => (string) ($by ?? $this->owner)->id, '--actor' => 'ai-manager', '--json' => true]);

        return json_decode(trim(Artisan::output()), true)['results'][0];
    }

    public function test_drawing_makes_nothing_and_says_where_each_part_came_from(): void
    {
        $result = $this->draw();
        $blueprint = Blueprint::query()->sole();

        $this->assertSame('done', $result['outcome']);
        $this->assertSame(0, Group::query()->count());
        // 建てる順に並び、形の崩れたものと二つめの名前は無い
        $this->assertSame(['name', 'group', 'group', 'topic', 'event'], array_column($blueprint->items, 'kind'));
        // 紹介文に無い「もとの文」は、もとの文として見せない
        $this->assertSame(['みずおと井戸の会', null, null, null, '活動報告会は 2027年1月24日'], array_column($blueprint->items, 'from'));
    }

    public function test_a_number_or_promise_the_text_does_not_have_is_pointed_out(): void
    {
        $this->draw([
            ['kind' => 'stock', 'title' => '約束', 'content' => "２０２７年1月24日（日）14時から。\n見回りは月1回、4日前まで。どなたでも、誰でも。"],
            ['kind' => 'stock', 'title' => '予定', 'content' => '活動報告会は 1 月 24 日です。'],
        ]);
        $items = Blueprint::query()->sole()->items;
        $this->assertSame(['月1回', '4日', 'どなたでも', '誰でも'], $items[0]['odd']);
        $this->assertArrayNotHasKey('odd', $items[1]);
    }

    /** オーナーが管理人室に書いて、管理人のいちばん新しい書き込みを返す */
    private function say(string $body): string
    {
        $this->actingAs($this->owner)->post('/topics/'.$this->topic()->id.'/comments', ['body' => $body])->assertRedirect();

        return $this->last();
    }

    private function last(): string
    {
        return (string) GroupTopicComment::query()->where('member_id', '!=', $this->owner->id)->orderByDesc('id')->value('body');
    }

    private function topic(): GroupTopic
    {
        return ManagerTopic::topic() ?? throw new \LogicException;
    }

    /** 設置して、紹介文から描き、管理人が返事をしたところまで */
    private function begin(?array $items = null): Blueprint
    {
        config(['priv8.manager_local' => true, 'priv8.manager_owner_room' => true]);
        app(ManagerTopic::class)->open($this->owner);
        $this->draw($items);
        app(ManagerTopic::class)->reply($this->topic(), $this->owner, '村に井戸、すてきです。');

        return Blueprint::query()->sole();
    }

    /** @param list<string>|null $choices */
    private function assertChoices(?array $choices): void
    {
        $this->actingAs($this->owner)->get('/topics/'.$this->topic()->id)->assertInertia(fn (AssertableInertia $p) => $p->where('priv8ManagerChoices', $choices));
    }

    public function test_the_manager_offers_one_thing_at_a_time_and_makes_only_what_the_owner_agrees_to(): void
    {
        $this->begin();
        // 返事の後ろに、一つめだけが続く。ほかの部屋や催しのことは、まだ言わない
        $this->assertStringContainsString("すてきです。\n\nまず、SNS の名前は「みずおと井戸の会」", $this->last());
        $this->assertStringNotContainsString('お知らせ', $this->last());
        $this->assertChoices(['この名前と色にする', 'いまは決めない']);

        $room = $this->say('この名前と色にする');
        $this->assertSame('みずおと井戸の会', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
        $this->assertStringContainsString('ここでは「グループ」と呼びます', $room);
        $this->assertStringNotContainsString('事務局', $room);
        $this->assertSame(0, Group::query()->where('name', 'お知らせ')->count());

        // 書いて答えてもよい
        $post = $this->say('いいよ！');
        $this->assertTrue((bool) Group::query()->where('name', 'お知らせ')->sole()->is_default);
        $this->assertStringContainsString('「お知らせ」ができました', $post);
        $this->assertStringContainsString('「トピック」と呼びます', $post);

        // はじめの 3 つで止まり、あとはオーナーのペース
        $pause = $this->say('いまは書かない');
        $this->assertSame(0, GroupTopic::query()->where('name', 'ようこそ')->count());
        $this->assertStringContainsString('はじめの形は、ここまでです', $pause);
        $this->assertStringNotContainsString('活動報告会', $pause);
        $this->assertChoices(['次は？']);

        $this->assertStringContainsString("「活動報告会」\n1月24日（日）14:00、市民センター", $this->say('次は？'));
        $done = $this->say('この集まりを知らせる');
        $this->assertSame('2027-01-24', GroupEvent::query()->sole()->open_date->format('Y-m-d'));
        $this->assertStringNotContainsString('事務局', $done);
        $this->assertStringContainsString('（入れた人にだけ見えます）', $this->say('続き'));
        $this->assertStringContainsString('「会費」は、どうなっていますか？', $this->say('この部屋を作る'));
        $this->assertTrue(SecretRooms::is(SecretRooms::revealing(fn (): int => (int) Group::query()->where('name', '事務局')->sole()->id)));
        $this->assertChoices(null);
        // AI には一度も回していない
        $this->assertSame(0, ManagerRead::query()->count());
    }

    public function test_other_words_go_to_the_ai_which_can_change_what_was_offered(): void
    {
        $blueprint = $this->begin();
        $this->say('名前は「井戸ばた」がいいな');
        $read = app(LocalReader::class)->next();
        $this->assertStringContainsString('みずおと井戸の会', $read['plan']['asking']);

        Artisan::call('priv8:kit:make', ['kind' => 'plan', 'spec' => json_encode(['title' => '答え', 'answer' => 'yes', 'change' => ['name' => '井戸ばた']]), '--by' => (string) $this->owner->id, '--actor' => 'ai-manager', '--json' => true]);
        $this->assertSame('done', json_decode(trim(Artisan::output()), true)['results'][0]['outcome']);
        $this->assertSame('井戸ばた', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
        app(LocalReader::class)->reply($read['id'], '「井戸ばた」、いいですね。');
        $this->assertStringContainsString('ここでは「グループ」と呼びます', $this->last());

        // ほかの話をしたあとの「はい」は、勧めたものへの答えとは限らない
        app(ManagerTopic::class)->reply($this->topic(), $this->owner, 'Flow を使っていいですか？');
        $this->say('はい');
        $this->assertSame(0, Group::query()->where('name', 'お知らせ')->count());
        $this->assertNotNull(app(LocalReader::class)->next());

        // 部屋の名前を変えたら、書くものも付いていく
        app(BlueprintTalk::class)->decide($this->owner, 'yes', ['name' => '掲示板']);
        $this->assertSame(['掲示板'], array_values(array_unique(array_filter(array_column($blueprint->refresh()->items, 'group')))));
        $this->assertStringContainsString('ようこそ', (string) app(BlueprintTalk::class)->due($this->owner));
    }

    public function test_a_day_the_text_does_not_give_is_said_to_be_unsure(): void
    {
        $event = fn (string $title, string $date): array => ['kind' => 'event', 'group' => '広場', 'title' => $title, 'date' => $date, 'from' => '活動報告会は'];
        Group::factory()->create(['name' => '広場']);
        $this->begin([$event('報告会', '2027-01-24'), $event('旅', '2027-08-01')]);
        $this->assertStringNotContainsString('確かめられませんでした', $this->last());
        $this->assertStringContainsString("8月1日（日）\n日にちは、いただいた文章では確かめられませんでした", $this->say('いまは知らせない'));
    }

    public function test_what_the_owner_turned_down_is_not_offered_again_nor_what_belongs_in_it(): void
    {
        $this->begin();
        $this->say('いまは決めない');
        // 部屋を断ったら、そこに書くものも勧めない
        $this->assertStringContainsString('「事務局」', $this->say('いまは作らない'));
        $this->assertStringContainsString('これで全部です', $this->say('いまは作らない'));
        $this->assertSame([0, 0], [Group::query()->whereIn('name', ['お知らせ', '事務局'])->count(), GroupEvent::query()->count()]);
        $this->assertChoices(null);
    }

    public function test_a_room_for_a_few_is_left_out_where_it_cannot_be_hidden(): void
    {
        config(['priv8.secret_room' => false]);
        $this->assertStringContainsString('中身 4 つ', $this->draw()['message']);
    }

    public function test_only_the_owner_can_draw_or_answer(): void
    {
        $member = Member::factory()->create();
        $this->assertSame('refused', $this->draw(by: $member)['outcome']);
        $this->assertSame('refused', $this->draw([['kind' => 'rocket']])['outcome']);
        $this->draw();
        $talk = app(BlueprintTalk::class);
        $this->assertNull($talk->due($member));
        $this->assertNotNull($talk->due($this->owner));
        $this->assertNull($talk->choices($member));
        $this->assertSame('', $talk->decide($member, 'yes'));
        config(['priv8.blueprint' => false]);
        $this->assertNull($talk->choices($this->owner));
        $this->assertSame('refused', $this->draw()['outcome']);
    }

    public function test_the_manager_is_asked_to_draw_only_for_a_long_text_and_the_link_is_never_lost(): void
    {
        $run = fn (string $mode, array $in): string => Process::input((string) json_encode($in))->run([PHP_BINARY, base_path('.agents/skills/openpne-local/scripts/responder.php'), $mode])->output();
        $c = ['owner_id' => 1, 'ai_id' => 2, 'member_id' => 1, 'member_name' => 'オーナー', 'kind' => 'room', 'ai_name' => '管理人', 'body' => str_repeat(self::SOURCE, 3), 'before' => [], 'url' => 'http://localhost', 'blueprint' => true];
        $this->assertStringContainsString('"kind": "blueprint"', $run('prompt', $c));
        $this->assertStringNotContainsString('"kind": "blueprint"', $run('prompt', ['body' => 'こんにちは'] + $c));
        $this->assertStringNotContainsString('"kind": "blueprint"', $run('prompt', ['blueprint' => false] + $c));

        // 呼び名だけを決めて終わらず、紹介文を貼ってもらうよう誘う
        $named = ['answer' => (string) json_encode(['reply' => '了解です、変えました。', 'settings' => ['owner_name' => '事務局長'], 'groups' => []])];
        $said = fn (array $c): string => (string) base64_decode((string) preg_replace('/.*^reply\t(\S+).*/ms', '$1', $run('actions', ['context' => $c] + $named)));
        $this->assertStringContainsString('紹介文があれば、丸ごと', $said(['asks_name' => true] + $c));
        $this->assertSame('了解です、変えました。', $said(['asks_name' => false] + $c));
        $this->assertSame('了解です、変えました。', $said(['asks_name' => true, 'blueprint' => false] + $c));

        // もとの文は、AI に書き写させず、書き込みから付ける
        $args = explode("\0", $run('group-args', ['op' => ['op' => 'make', 'kind' => 'blueprint', 'spec' => ['title' => '会', 'items' => []]], 'context' => $c]));
        $this->assertSame($c['body'], json_decode((string) end($args), true)['source']);

        // 描いただけなのに、名前や色を先に変えない。変えたとも言わせない
        $answer = (string) json_encode(['reply' => '', 'settings' => ['sns_name' => '井戸の会'], 'groups' => [['op' => 'create', 'name' => '部屋'], ['op' => 'make', 'kind' => 'blueprint', 'spec' => ['title' => '会', 'items' => []]]]]);
        $did = $run('actions', ['context' => $c, 'answer' => $answer]);
        $this->assertSame([1, 0], [substr_count($did, "group\t"), substr_count($did, "setting\t")]);
        $this->assertStringContainsString('次に勧めるものは、この返事のすぐ後ろに自動で続く', $run('followup', ['context' => $c, 'answer' => $answer, 'done' => '', 'failed' => '']));

        // 勧めている間だけ、答えの読み取り方を渡す
        $this->assertStringNotContainsString('"kind": "plan"', $run('prompt', $c));
        $this->assertStringContainsString('"answer": "yes"', $run('prompt', ['plan' => ['asking' => '名前はどうですか？']] + $c));
        $this->assertStringContainsString('"answer": "next"', $run('prompt', ['plan' => ['asking' => null]] + $c));
        $this->assertStringContainsString('"answer":"yes"', $run('group-args', ['op' => ['op' => 'make', 'kind' => 'plan', 'spec' => ['answer' => 'yes']], 'context' => $c]));
    }
}
