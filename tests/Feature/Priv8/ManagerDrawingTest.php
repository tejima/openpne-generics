<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Manager\Drawing\SvgPainter;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Files\FileStorage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 管理人が図で絵を描く（manager-drawing） */
class ManagerDrawingTest extends TestCase
{
    use RefreshDatabase;

    private const RED = '<svg viewBox="0 0 10 10" xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10" fill="#ff0000"/></svg>';

    private Member $asker;

    private Group $gohan;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.flow' => true, 'priv8.manager_ask' => true, 'priv8.manager_power' => true, 'priv8.manager_look' => true,
            'priv8.manager_image' => true, 'priv8.ai_manager' => true, 'priv8.manager_room' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->asker = Member::factory()->create(['name' => '大家']);
        $this->asker->forceFill(['admin_granted_at' => now(), 'last_login_at' => now()])->save();
        $this->gohan = Group::factory()->create(['name' => 'ごはん']);
        GroupMember::factory()->admin()->create(['group_id' => $this->gohan->id, 'member_id' => $this->asker->id]);
    }

    private function room(): Group
    {
        return app(ManagerRoom::class)->ensure() ?? $this->fail('管理人室がない');
    }

    private function say(string $body): void
    {
        $this->actingAs($this->asker)->postJson("/groups/{$this->room()->id}/talk", ['body' => $body])->assertSuccessful();
    }

    private function last(): GroupMessage
    {
        return GroupMessage::query()->where('group_id', $this->room()->id)->latest('id')->firstOrFail();
    }

    private function press(int $index): void
    {
        $this->postJson("/flow/{$this->room()->id}/choices/{$this->last()->id}", ['index' => $index])->assertOk();
    }

    /** @return array{int, int, int} */
    private static function at(string $png, float $x, float $y): array
    {
        $image = imagecreatefromstring($png);
        $c = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) * $x), (int) (imagesy($image) * $y)));

        return [$c['red'], $c['green'], $c['blue']];
    }

    private static function svg(string $inside, string $box = '0 0 100 100'): string
    {
        return '<svg viewBox="'.$box.'" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'.$inside.'</svg>';
    }

    public function test_shapes_lines_and_holes_are_painted_where_svg_says(): void
    {
        $png = SvgPainter::png(self::svg('<rect width="100" height="100" fill="#0000ff"/>'
            .'<g transform="translate(50 50) rotate(90)" fill="#ff0000"><path d="M-40-10h80v20h-80z"/></g>'
            .'<path d="M5 5h20v20h-20z M10 10v10h10v-10z" fill="#00ff00"/>'
            .'<path d="M70 80a10 10 0 0120 0" fill="none" stroke="#ffffff" stroke-width="4"/>'
            .'<circle cx="80" cy="20" r="10" style="fill:#000;opacity:.5"/>'));
        $this->assertSame([255, 0, 0], self::at($png, 0.5, 0.2), '回した形');
        $this->assertSame([0, 0, 255], self::at($png, 0.2, 0.5));
        $this->assertSame([0, 255, 0], self::at($png, 0.07, 0.15));
        $this->assertSame([0, 0, 255], self::at($png, 0.15, 0.15), '逆回りの穴');
        $this->assertSame([255, 255, 255], self::at($png, 0.8, 0.7), 'くっつけて書いた弧');
        $this->assertEqualsWithDelta(127, self::at($png, 0.8, 0.2)[2], 3);
    }

    public function test_gradients_and_reuse_work(): void
    {
        $png = SvgPainter::png(self::svg('<defs><linearGradient id="g"><stop offset="0" stop-color="#000000"/><stop offset="100%" stop-color="#ffffff"/></linearGradient>'
            .'<radialGradient id="r"><stop offset="0" stop-color="#ff0000"/><stop offset="1" stop-color="#0000ff"/></radialGradient><rect id="b" width="20" height="20" fill="url(#r)"/></defs>'
            .'<rect width="200" height="50" fill="url(#g)"/><use xlink:href="#b" x="100" y="70"/>', '0 0 200 100'));
        $this->assertSame([1200, 600], array_slice((array) getimagesizefromstring($png), 0, 2));
        $this->assertEqualsWithDelta(128, self::at($png, 0.5, 0.2)[0], 4);
        $this->assertGreaterThan(230, self::at($png, 0.55, 0.8)[0]);
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            '字' => [self::svg('<text x="1" y="1">a</text>')],
            '画像' => [self::svg('<image href="http://example.com/a.png"/>')],
            'スクリプト' => [self::svg('<script>alert(1)</script>')],
            'ENTITY' => ['<!DOCTYPE svg [<!ENTITY a SYSTEM "file:///etc/passwd">]>'.self::svg('<rect width="1" height="1"/>')],
            '壊れた形' => ['<svg viewBox="0 0 1 1"><rect'],
            '空' => [''],
            '何も無い' => [self::svg('')],
            '自分を使う' => [self::svg('<g id="a"><use href="#a"/></g>')],
            '巨大' => [self::svg(str_repeat('<rect width="1" height="1"/>', 501))],
            '読めない色' => [self::svg('<rect width="1" height="1" fill="chartreuse"/>')],
        ];
    }

    #[DataProvider('refused')]
    public function test_what_it_cannot_paint_is_refused_with_a_reason(string $svg): void
    {
        $this->expectException(ManagerRefused::class);
        SvgPainter::png($svg);
    }

    public function test_the_drawing_is_shown_then_becomes_the_icon_and_can_be_redrawn(): void
    {
        Storage::fake();
        $reader = app(ManagerReader::class);
        $reader->next(); // 係が来ている
        $this->say('ごはんグループのアイコンを、湯気の立つ鍋の絵にして');
        $job = $reader->next();
        $this->assertNotNull($job);
        $this->assertNull($job['drawing']);
        $reader->answer($job['id'], ['changes' => [['kind' => 'image', 'place' => 'group', 'id' => $this->gohan->id, 'svg' => self::RED]]]);
        $this->assertStringContainsString('下の絵に変える', $this->last()->body);
        $this->assertSame(1, $this->last()->pictures()->count());
        $this->assertNull($this->gohan->refresh()->file_id);
        $files = File::query()->count();
        $this->press(1);
        $this->assertSame($files - 1, File::query()->count(), 'やめたら、描いた絵を片付ける');

        $this->say('もう少し明るい絵に描き直して');
        $job = $reader->next();
        $this->assertSame(self::RED, $job['drawing']['svg'] ?? null);
        $reader->answer($job['id'], ['changes' => [['kind' => 'image', 'place' => 'group', 'id' => $this->gohan->id, 'svg' => self::RED]]]);
        $this->press(0);
        $file = File::query()->findOrFail($this->gohan->refresh()->file_id);
        $this->assertSame([255, 0, 0], self::at((string) stream_get_contents(app(FileStorage::class)->readStream($file)), 0.5, 0.5));
        $this->press(0); // 元に戻す
        $this->assertNull($this->gohan->refresh()->file_id);
    }

    public function test_a_picture_alone_and_a_place_not_named(): void
    {
        $reader = app(ManagerReader::class);
        $reader->next();
        $this->say('冬の山小屋の絵を描いて');
        $job = $reader->next();
        $files = File::query()->count();
        try {
            $reader->answer($job['id'], ['changes' => [['kind' => 'image', 'place' => 'group', 'svg' => self::RED]]]);
            $this->fail('管理人室のアイコンを変えようとした');
        } catch (ManagerRefused $e) {
            $this->assertSame(ManagerRoom::WHICH, $e->getMessage());
        }
        $this->assertSame($files, File::query()->count());
        $reader->answer($job['id'], ['say' => '雪の夜にしました。', 'changes' => [['kind' => 'draw', 'svg' => self::RED]]]);
        $this->assertSame('雪の夜にしました。', $this->last()->body);
        $this->assertSame(1, $this->last()->pictures()->count());
    }

    public function test_a_background_is_tried_on_first(): void
    {
        $reader = app(ManagerReader::class);
        $reader->next();
        $this->say('背景を夕焼けの絵にして');
        $reader->answer($reader->next()['id'], ['changes' => [['kind' => 'image', 'place' => 'background', 'svg' => self::RED]]]);
        $this->assertStringContainsString('背景をこの絵に', $this->last()->body);
        $this->assertStringContainsString('試着', $this->last()->body);
    }

    public function test_without_the_reader_it_says_it_cannot_draw(): void
    {
        config(['priv8.manager_room' => false]);
        $this->actingAs($this->asker)->postJson("/groups/{$this->gohan->id}/talk", ['body' => '管理人さん、アイコンを鍋の絵にして'])->assertSuccessful();
        $this->assertStringContainsString('いまは絵を描けません', GroupMessage::query()->where('group_id', $this->gohan->id)->latest('id')->value('body'));
    }
}
