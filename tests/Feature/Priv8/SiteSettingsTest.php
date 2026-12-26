<?php

namespace Tests\Feature\Priv8;

use App\Support\Priv8SiteSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: サイトごとのオン・オフ（config/priv8_sites.php、App\Support\Priv8SiteSettings） */
class SiteSettingsTest extends TestCase
{
    private const array CONFIG = ['kit_fusion' => false, 'talk_to_flow' => true, 'flow_slot_ask_end' => 0, 'group' => null, 'words' => 'a,b', 'payjp' => ['secret_key' => '']];

    public function test_only_the_listed_settings_of_that_site_change(): void
    {
        $sites = [
            'one.example' => ['PRIV8_KIT_FUSION' => true, 'PRIV8_FLOW_SLOT_ASK_END' => 15, 'PRIV8_GROUP' => 10],
            'two.example' => ['PRIV8_TALK_TO_FLOW' => false],
        ];

        $this->assertSame(
            array_replace(self::CONFIG, ['kit_fusion' => true, 'flow_slot_ask_end' => 15, 'group' => 10]),
            Priv8SiteSettings::apply(self::CONFIG, $sites, 'https://one.example'),
        );
        // .env でオンのものも、書けばオフにできる
        $this->assertSame(array_replace(self::CONFIG, ['talk_to_flow' => false]), Priv8SiteSettings::apply(self::CONFIG, $sites, 'https://two.example/'));
        $this->assertSame(self::CONFIG, Priv8SiteSettings::apply(self::CONFIG, $sites, 'http://localhost'));
        $this->assertSame(self::CONFIG, Priv8SiteSettings::apply(self::CONFIG, $sites, null));
    }

    #[DataProvider('mistakes')]
    public function test_a_mistake_is_refused_on_every_site(string $name, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Priv8SiteSettings::apply(self::CONFIG, ['one.example' => [$name => $value]], 'http://localhost');
    }

    /** @return array<string, array{string, mixed}> */
    public static function mistakes(): array
    {
        return [
            '無い名前' => ['PRIV8_KIT_FUSIN', true],
            'オン・オフに文字' => ['PRIV8_KIT_FUSION', 'true'],
            '整数にオン・オフ' => ['PRIV8_FLOW_SLOT_ASK_END', true],
            '文字列の設定' => ['PRIV8_WORDS', 'x'],
            '決まっていない所に文字列' => ['PRIV8_GROUP', 'secret'],
            '鍵のまとまり' => ['PRIV8_PAYJP', ['secret_key' => 'x']],
        ];
    }
}
