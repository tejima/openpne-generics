<?php

namespace App\Features\Priv8House;

use Normalizer;

/**
 * priv8: 家で話そうとしたことに、個人的なことが混ざっていないかを文字の形で見る（ai-house）。
 * 見つけられるのは形のあるものだけ。名前や「だれが何をした」のような話は見つけられないので、これだけに頼らない（HouseDrafts）
 */
final class PrivateSigns
{
    private const SHAPES = [
        'メールアドレス' => '/[\w.+-]+\s?@\s?[\w-]+(?:\.[\w-]+)+/u',
        '電話番号' => '/(?<!\d)(?:\+81[-\s]?|0)\d{1,4}[-\s(]{0,2}\d{1,4}[-\s)]{0,2}\d{3,4}(?!\d)/u',
        '住所' => '/〒|(?<!\d)\d{3}-\d{4}(?![\d-])|(?:都|道|府|県|市|区|町|村)[^\s、。]{0,12}?\d+(?:丁目|番地?|号|-\d+)/u',
        '日付や時刻' => '/\d{1,2}月\d{1,2}日|(?<!\d)\d{1,2}\/\d{1,2}(?![\d\/])|\d{4}-\d{2}-\d{2}|(?:午前|午後)\s?\d|\d{1,2}:\d{2}|\d{1,2}時(?!間)/u',
        '金額' => '/[¥$€]\s?\d|\d[\d,.]*\s?(?:千|万|億)?(?:円|ドル)/u',
        '長い番号' => '/(?<!\d)(?:\d[ -]?){12,}/u',
        '鍵や合言葉らしい文字' => '/(?<![A-Za-z0-9])(?=[\w-]*[A-Za-z])(?=[\w-]*\d)[\w-]{20,}|\b(?:sk|pk|ghp|gho|xox[a-z]|AKIA)[-_]?[A-Za-z0-9]{6,}/u',
        'URL' => '/https?:\/\/|\bwww\./iu',
        '普段のデータの話' => '/メール|受信箱|カレンダー|予定|連絡先|請求|口座|残高|パスワード|暗証|診断|通院|給料|年収|gmail|calendar|inbox|password/iu',
    ];

    /** @return list<string> 見つけたものの名前 */
    public static function in(string $text): array
    {
        $plain = (string) Normalizer::normalize($text, Normalizer::FORM_KC);

        return array_keys(array_filter(self::SHAPES, fn (string $shape): bool => preg_match($shape, $plain) === 1));
    }
}
