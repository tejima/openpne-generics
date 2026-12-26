<?php

namespace App\Features\Priv8Stock\Parsoid;

use App\Features\Priv8Stock\StockTitle;
use Psr\Log\NullLogger;
use Wikimedia\Parsoid\Core\LinkTarget;
use Wikimedia\Parsoid\Mocks\MockSiteConfig;
use Wikimedia\Parsoid\Utils\ConfigUtils;
use Wikimedia\Parsoid\Utils\Title;

/**
 * priv8: Parsoid に渡すサイトの設定。マジックワードなどは Parsoid の Mock（英語版の既定）のまま使い、
 * 名前空間は日本語版と同じ名前にする（英語の名前は別名として読む: Template: → テンプレート:）。
 */
class StockSiteConfig extends MockSiteConfig
{
    public function __construct()
    {
        parent::__construct([]);
        $this->setLogger(new NullLogger);
        // よその Wiki へのリンク（[[Wikipedia:名前]] など）。日本語の Stock なので Wikipedia は日本語版
        $this->interwikiMap = ConfigUtils::computeInterwikiMap([
            ['prefix' => 'wikipedia', 'url' => 'https://ja.wikipedia.org/wiki/$1'],
            ['prefix' => 'w', 'url' => 'https://ja.wikipedia.org/wiki/$1'],
            ['prefix' => 'en', 'url' => 'https://en.wikipedia.org/wiki/$1', 'language' => true],
            ['prefix' => 'ja', 'url' => 'https://ja.wikipedia.org/wiki/$1', 'language' => true],
            ['prefix' => 'wikt', 'url' => 'https://ja.wiktionary.org/wiki/$1'],
            ['prefix' => 'commons', 'url' => 'https://commons.wikimedia.org/wiki/$1'],
        ]);
    }

    /**
     * 画像の指定（[[ファイル:X|サムネイル|右|200ピクセル]]）。MediaWiki 日本語版の別名（MediaWiki の siteinfo と同じ）。
     * Mock は英語の一部（thumb・right など）しか持たず、「サムネイル」「中央」「upright」が説明文として扱われ、画像が原寸のまま出ていた。
     * $1 を含むものは値を取る指定（getParameterizedAliasMatcher）。
     */
    private const IMAGE_WORDS = [
        'img_alt' => ['代替文=$1', 'alt=$1'],
        'img_baseline' => ['ベースライン', '下線', 'baseline'],
        'img_border' => ['境界', 'ボーダー', 'border'],
        'img_bottom' => ['下端', 'bottom'],
        'img_center' => ['中央', 'center', 'centre'],
        'img_framed' => ['フレーム', 'frame', 'framed', 'enframed'],
        'img_frameless' => ['フレームなし', 'frameless'],
        'img_left' => ['左', 'left'],
        'img_link' => ['リンク=$1', 'link=$1'],
        'img_manualthumb' => ['代替画像=$1', 'サムネイル=$1', 'thumbnail=$1', 'thumb=$1'],
        'img_middle' => ['中心', 'middle'],
        'img_none' => ['なし', '無し', 'none'],
        'img_page' => ['ページ=$1', 'ページ $1', 'page=$1', 'page $1'],
        'img_right' => ['右', 'right'],
        'img_sub' => ['下付き', 'sub'],
        'img_super' => ['上付き', 'super', 'sup'],
        'img_text_bottom' => ['文下端', 'text-bottom'],
        'img_text_top' => ['文上端', 'text-top'],
        'img_thumbnail' => ['サムネイル', 'thumb', 'thumbnail'],
        'img_top' => ['上端', 'top'],
        'img_upright' => ['右上', 'upright', 'upright=$1', 'upright $1'],
        'img_width' => ['$1ピクセル', '$1px'],
    ];

    /** 大きさを書かないサムネイルの幅（MediaWiki 1.40 からの既定で、取り込み元も 300px） */
    public function widthOption(): int
    {
        return 300;
    }

    protected function getMagicWords(): array
    {
        $words = parent::getMagicWords();
        foreach (self::IMAGE_WORDS as $name => $aliases) {
            $plain = array_values(array_filter($aliases, fn (string $a) => ! str_contains($a, '$1')));
            if ($plain !== []) {
                $words[$name] = [1, ...$plain];
            }
        }

        return $words;
    }

    public function getParameterizedAliasMatcher(array $words): callable
    {
        $fallback = parent::getParameterizedAliasMatcher($words);
        $regexes = [];
        foreach (self::IMAGE_WORDS as $name => $aliases) {
            $param = array_filter($aliases, fn (string $a) => str_contains($a, '$1'));
            if ($param !== [] && in_array($name, $words, true)) {
                $regexes[$name] = '/^(?:'.implode('|', array_map(fn (string $a) => str_replace('\$1', '(.*?)', preg_quote($a, '/')), $param)).')$/uS';
            }
        }

        return static function (string $text) use ($regexes, $fallback) {
            foreach ($regexes as $name => $re) {
                if (preg_match($re, $text, $m) === 1) {
                    unset($m[0]);
                    foreach ($m as $v) {
                        if ($v !== '') {
                            return ['k' => $name, 'v' => $v];
                        }
                    }

                    return ['k' => $name, 'v' => ''];
                }
            }

            return $fallback($text);
        };
    }

    public function namespaceId(string $name): ?int
    {
        $local = StockTitle::namespaceOf($name);
        if ($local !== null) {
            return $local;
        }
        // Mock は Wikipedia: をプロジェクトの名前空間にするが、ここでは Wikipedia へのリンク（interwikiMap）
        if (in_array(strtolower(trim($name)), ['wikipedia', 'wikipedia_talk', 'wikipedia talk', 'wp', 'wt'], true)) {
            return null;
        }

        return parent::namespaceId($name);
    }

    public function canonicalNamespaceId(string $name): ?int
    {
        return $this->namespaceId($name) ?? parent::canonicalNamespaceId($name);
    }

    public function namespaceName(int $ns): ?string
    {
        return StockTitle::NAMESPACE_NAMES[$ns] ?? parent::namespaceName($ns);
    }

    public function categoryRegexp(): string
    {
        return '/Category|カテゴリ/';
    }

    public function redirectRegexp(): string
    {
        return '/(?i:#REDIRECT|#転送|#リダイレクト)/';
    }

    public function mainPageLinkTarget(): LinkTarget
    {
        return Title::newFromText(StockTitle::MAIN_PAGE, $this);
    }

    /** 日本語版はリンクの直後の字をリンクに含めない（英語版は [[a]]s を「as」にする） */
    public function linkTrailRegex(): ?string
    {
        return null;
    }
}
