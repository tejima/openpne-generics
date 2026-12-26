<?php

namespace Tests\Feature\Priv8;

use App\Features\Member\Actions\SetAvatar;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Files\FileStorage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 管理人に画像の差し替えとアプリの出し入れを頼む（manager-image・manager-apps、App\Features\Priv8Manager\Site） */
class ManagerPictureTest extends TestCase
{
    use RefreshDatabase;

    private Member $asker;

    private Member $hana;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'openpne.surface_mode' => 'modern_default', 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.manager_look' => true, 'priv8.manager_image' => true,
            'priv8.manager_apps' => true, 'priv8.manager_power_members_until' => now()->addDay()->timestamp, 'priv8.ai_manager' => true, 'priv8.maps' => true, 'priv8.nav_hidden' => ['/stock']]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        Member::factory()->create(['name' => '大家'])->forceFill(['admin_granted_at' => now(), 'last_login_at' => now()])->save();
        $this->asker = Member::factory()->create(['name' => '佐藤 健太']);
        $this->hana = Member::factory()->create(['name' => 'はなAI']);
        $this->group = Group::factory()->create(['name' => '相談']);
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->asker->id]);
    }

    private function picture(string $color = 'red'): UploadedFile
    {
        $image = imagecreatetruecolor(300, 200);
        imagefill($image, 0, 0, $color === 'red' ? 0xC03020 : 0x2030C0);
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent("{$color}.png", (string) ob_get_clean());
    }

    private function say(string $body, ?UploadedFile $picture = null, ?GroupMessage $to = null): GroupMessage
    {
        $this->actingAs($this->asker)->post("/groups/{$this->group->id}/talk", ['body' => $body] + ($picture === null ? [] : ['images' => [$picture]])
            + ($to === null ? [] : ['reply_to_message_id' => $to->id]), ['Accept' => 'application/json'])->assertSuccessful();

        return $this->last();
    }

    private function last(): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->group->id)->latest('id')->firstOrFail();
    }

    private function press(GroupMessage $message, int $index = 0): GroupMessage
    {
        $this->actingAs($this->asker)->postJson("/flow/{$this->group->id}/choices/{$message->id}", ['index' => $index])->assertOk();

        return $this->last();
    }

    private function red(?int $file): bool
    {
        $image = imagecreatefromstring((string) stream_get_contents(app(FileStorage::class)->readStream(File::query()->findOrFail($file))));
        $c = imagecolorsforindex($image, (int) imagecolorat($image, 5, 5));

        return $c['red'] > $c['blue'];
    }

    private function token(SnsSettingKey $key): ?int
    {
        return File::query()->where('name', (string) app(SnsSettingService::class)->get($key))->value('id');
    }

    public function test_the_group_icon_becomes_the_pasted_picture_and_goes_back(): void
    {
        $this->press($this->say('管理人さん、ここのアイコンをこの画像にして', $this->picture()));
        $first = $this->group->refresh()->file_id;
        $this->assertTrue($this->red($first));
        $this->actingAs($this->asker)->get("/flow/{$this->group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('current.picture', fn ($url) => is_string($url)));

        $ask = $this->say('管理人さん、相談グループのアイコン画像がカッコ悪いからこんな風に変えて', $this->picture('blue'));
        $this->assertStringContainsString('「相談」のアイコンを、下の画像に変える', $ask->body);
        $this->assertStringContainsString('左がいまの画像、右が新しい画像', $ask->body);
        $this->assertSame(2, $ask->images()->count());
        $this->assertSame($first, $this->group->refresh()->file_id);
        $done = $this->press($ask);
        $second = $this->group->refresh()->file_id;
        $this->assertFalse($this->red($second));

        $this->press($done);
        $this->assertSame($first, $this->group->refresh()->file_id);
        $this->assertTrue($this->red($first));
        $this->assertNull(File::query()->find($second));
    }

    public function test_every_other_place_can_be_changed_and_put_back(): void
    {
        app(SetAvatar::class)($this->hana, $this->picture());
        $before = $this->hana->avatar()->value('file_id');
        $done = $this->press($this->say('管理人さん、はなAIさんの写真をこれに変えて', $this->picture('blue')));
        $this->assertFalse($this->red($this->hana->avatar()->value('file_id')));
        $this->press($done);
        $this->assertSame($before, $this->hana->avatar()->value('file_id'));

        $this->press($this->say('管理人さん、あなたのプロフィール画像をこれにして', $this->picture('blue')));
        $manager = Member::query()->where('name', 'コミュニティ管理人')->firstOrFail();
        $this->assertFalse($this->red($manager->avatar()->value('file_id')));

        $done = $this->press($this->say('管理人さん、ファビコン変えて', $this->picture()));
        $icon = File::query()->findOrFail($this->token(SnsSettingKey::BrandFaviconFile));
        $this->assertSame(['image/png', 512, 512], [$icon->type, $icon->width, $icon->height]);
        $this->press($done);
        $this->assertNull($this->token(SnsSettingKey::BrandFaviconFile));

        $this->press($this->say('管理人さん、SNSのロゴをこれにして', $this->picture()));
        $this->assertTrue($this->red($this->token(SnsSettingKey::BrandLogoFile)));
        $this->press($this->say('管理人さん、ロゴを外して'));
        $this->assertNull($this->token(SnsSettingKey::BrandLogoFile));

        $this->press($this->say('管理人さん、ここの上の写真をこれにして', $this->picture()));
        $this->assertTrue($this->red($this->group->cover()->value('file_id')));
    }

    public function test_the_login_page_shows_the_picture_to_guests(): void
    {
        $done = $this->press($this->say('管理人さん、ログインページの画像を変えて', $this->picture()));
        auth('member')->logout();
        $url = null;
        $this->get('/login')->assertInertia(function (AssertableInertia $page) use (&$url): void {
            $url = $page->toArray()['props']['priv8LoginPicture'];
        });
        $this->get((string) $url)->assertOk();

        $this->press($done);
        auth('member')->logout();
        $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('priv8LoginPicture', null));
    }

    public function test_a_photo_background_is_tried_on_first(): void
    {
        $ask = $this->say('管理人さん、背景をこの写真にして', $this->picture());
        $css = fn (Member $as): string => $this->actingAs($as)->getJson('/priv8/look')->json('css');
        $this->assertStringContainsString('/file/public/', $css($this->asker));
        $this->assertSame('', $css($this->hana));
        $photos = File::query()->where('explicit_visibility', 'public')->count();
        $this->press($ask, 1);
        $this->assertSame($photos - 1, File::query()->where('explicit_visibility', 'public')->count());

        $this->press($this->say('管理人さん、背景をこの写真にして', $this->picture()));
        $this->assertStringContainsString('background-size:cover', $css($this->hana));
        $this->press($this->say('管理人さん、背景の写真を外して'));
        $this->assertStringNotContainsString('background-size:cover', $css($this->hana));
    }

    public function test_it_asks_for_a_picture_and_goes_on_when_one_is_given(): void
    {
        $question = $this->say('管理人さん、ここのアイコン画像を変えて');
        $this->assertStringContainsString('どの画像にしますか', $question->body);
        $this->press($this->say('はい', $this->picture(), $question));
        $this->assertTrue($this->red($this->group->refresh()->file_id));

        // 少し前に自分が貼ったものも使える
        $this->say('これかわいい', $this->picture('blue'));
        $this->press($this->say('管理人さん、ここのアイコンをこの画像にして'));
        $this->assertFalse($this->red($this->group->refresh()->file_id));
    }

    /** @return array<string, array{string}> */
    public static function otherAsks(): array
    {
        return ['絵文字' => ['管理人さん、アイコンを⛺にして'], '名前' => ['管理人さん、ここの名前を「写真部」にして'], '色' => ['管理人さん、背景を青にして']];
    }

    #[DataProvider('otherAsks')]
    public function test_other_asks_are_not_read_as_pictures(string $ask): void
    {
        $body = $this->say($ask)->body;
        $this->assertStringNotContainsString('画像', $body);
        $this->assertMatchesRegularExpression('/こう変えます|こんな見た目/u', $body);
    }

    public function test_an_app_goes_out_and_comes_back_with_its_contents(): void
    {
        $open = fn (int $status) => $this->actingAs($this->hana)->get('/map')->assertStatus($status);
        $open(200);
        $ask = $this->say('管理人さん、Mapを外して');
        $this->assertStringContainsString('アプリ：Map を外す', $ask->body);
        $this->assertStringContainsString('中身は消えず', $ask->body);
        $open(200);
        $done = $this->press($ask);
        $open(404);
        $this->actingAs($this->asker)->get("/flow/{$this->group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('priv8Maps', false));
        $this->assertStringContainsString('もう外してあります', $this->say('管理人さん、マップを消して')->body);
        $this->press($done);
        $open(200);

        // メニューから外してあったアプリも、入れれば入口が出る
        $this->press($this->say('管理人さん、ストックを入れて'));
        $this->actingAs($this->asker)->get("/flow/{$this->group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('priv8NavHidden', []));
    }

    public function test_taking_flow_out_keeps_the_talk_open_so_it_can_come_back(): void
    {
        $done = $this->press($this->say('管理人さん、Flowを外して'));
        $this->actingAs($this->asker)->get("/flow/{$this->group->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('priv8NavHidden', ['/stock', '/flow']));
        $this->press($done);
        $this->actingAs($this->asker)->get("/flow/{$this->group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('priv8NavHidden', ['/stock']));
    }

    public function test_the_reader_can_change_pictures_of_this_talk_only(): void
    {
        $reader = app(ManagerReader::class);
        $reader->next(); // 係が来ている
        $elsewhere = app(SetAvatar::class)($this->hana, $this->picture())->file_id;
        $this->actingAs($this->asker)->post("/groups/{$this->group->id}/talk", ['body' => '管理人さん、今度の集まりの雰囲気が出るように、ここの顔になる絵をこれに取り替えておいてほしいな。よろしく', 'images' => [$this->picture()]], ['Accept' => 'application/json']);
        $job = $reader->next();
        $this->assertNotNull($job);
        $this->assertStringContainsString('"kind":"image"', implode($job['more']));
        try {
            $reader->answer($job['id'], ['changes' => [['kind' => 'image', 'place' => 'group', 'image' => $elsewhere]]]);
            $this->fail('この会話の外の画像が使えた');
        } catch (ManagerRefused) {
        }
        $reader->answer($job['id'], ['changes' => [['kind' => 'image', 'place' => 'group', 'image' => $job['request']['images'][0]], ['kind' => 'app', 'app' => 'map', 'on' => false]]]);
        $this->press($this->last());
        $this->assertTrue($this->red($this->group->refresh()->file_id));
        $this->actingAs($this->hana)->get('/map')->assertNotFound();
    }

    public function test_names_of_people_and_other_groups_can_be_changed(): void
    {
        $ask = $this->say('管理人さん、はなAIのニックネームを「はなちゃん」にして');
        $this->assertStringContainsString('はなAI → はなちゃん', $ask->body);
        $done = $this->press($ask);
        $this->assertSame('はなちゃん', $this->hana->refresh()->name);
        $this->press($done);
        $this->assertSame('はなAI', $this->hana->refresh()->name);

        $photo = Group::factory()->create(['name' => '写真']);
        GroupMember::factory()->admin()->create(['group_id' => $photo->id, 'member_id' => $this->hana->id]);
        $ask = $this->say('管理人さん、写真グループの名前を「写真部」にして');
        $this->assertStringContainsString('「写真」の名前：写真 → 写真部', $ask->body);
        $done = $this->press($ask);
        $this->assertSame(['写真部', '相談'], [$photo->refresh()->name, $this->group->refresh()->name]);
        $this->press($done);
        $this->assertSame('写真', $photo->refresh()->name);

        $this->press($this->say('管理人さん、佐藤健太さんを写真グループに入れて'));
        $this->assertTrue($photo->members()->where('member_id', $this->asker->id)->exists());
        $this->press($this->say('管理人さん、写真グループを消して'));
        $this->assertNull(Group::query()->find($photo->id));
        $this->assertNotNull(Group::query()->find($this->group->id));
    }

    public function test_the_manager_can_be_renamed_and_called_by_the_new_name(): void
    {
        $this->press($this->say('管理人さん、あなたの名前を「マスター」にして'));
        $manager = Member::query()->where('name', 'マスター')->firstOrFail();
        $answer = $this->say('マスター、ここの名前を「酒場」にして');
        $this->assertStringContainsString('相談 → 酒場', $answer->body);
        $this->assertSame((int) $manager->id, (int) $answer->member_id);
        $this->assertSame((int) $manager->id, (int) $this->say('管理人さん')->member_id);
    }

    public function test_nothing_happens_when_the_settings_are_off(): void
    {
        config(['priv8.manager_image' => false, 'priv8.manager_apps' => false]);
        $this->assertStringNotContainsString('こう変えます', $this->say('管理人さん、ここのアイコンをこの画像にして', $this->picture())->body);
        $this->assertStringNotContainsString('こう変えます', $this->say('管理人さん、Mapを外して')->body);
        $this->assertNull($this->group->refresh()->file_id);
    }
}
