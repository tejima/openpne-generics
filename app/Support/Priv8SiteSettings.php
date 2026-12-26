<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * priv8: サイトごとの機能のオン・オフ（config/priv8_sites.php）を、config/priv8.php の値に重ねる（site-settings、2026-12-25）。
 *
 * どのサイトかは APP_URL のホスト名で決める。書いてある項目だけが shared/.env より優先され、書いていない項目は今までどおり .env の値のまま。
 * 入れられるのは config/priv8.php の一番上の段の、オン・オフ（true / false）か整数の項目だけ。文字列は断る（秘密をリポジトリに入れないため）。
 */
final class Priv8SiteSettings
{
    /**
     * 書き間違いは、どのサイトの分でも、どの環境でも例外にする。反映のときは composer install の中の artisan で止まり、今の版が動き続ける。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, array<string, mixed>>  $sites
     * @return array<string, mixed>
     */
    public static function apply(array $config, array $sites, ?string $url): array
    {
        $values = [];
        foreach ($sites as $host => $settings) {
            $values[$host] = [];
            foreach ($settings as $name => $value) {
                $key = self::key($name);
                if (! array_key_exists($key, $config)) {
                    throw new InvalidArgumentException("config/priv8_sites.php: {$host} の {$name} という設定は無い");
                }
                $fits = is_bool($config[$key]) ? is_bool($value) : is_int($value) && ($config[$key] === null || is_int($config[$key]));
                if (! $fits) {
                    throw new InvalidArgumentException("config/priv8_sites.php: {$host} の {$name} に入れられるのは、オン・オフか整数だけ（元の設定と同じ種類）");
                }
                $values[$host][$key] = $value;
            }
        }

        return array_replace($config, $values[(string) parse_url((string) $url, PHP_URL_HOST)] ?? []);
    }

    /** PRIV8_KIT_FUSION → kit_fusion */
    public static function key(string $name): string
    {
        return str_starts_with($name, 'PRIV8_') ? strtolower(substr($name, 6)) : $name;
    }
}
