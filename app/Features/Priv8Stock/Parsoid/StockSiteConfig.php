<?php

namespace App\Features\Priv8Stock\Parsoid;

use App\Features\Priv8Stock\StockTitle;
use Illuminate\Support\Facades\File;
use Psr\Log\NullLogger;
use ReflectionClass;
use Wikimedia\Parsoid\Core\LinkTarget;
use Wikimedia\Parsoid\Mocks\MockSiteConfig;
use Wikimedia\Parsoid\Parsoid;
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
     * 画像の指定（[[ファイル:X|サムネイル|右|200ピクセル]]）の、名前 => 日本語版の書き方。$1 を含むものは値を取る指定。
     * Mock は英語の一部（thumb・right など）しか持たず、「サムネイル」「中央」「upright」が説明文として扱われ、画像が原寸のまま出ていた。
     * 一覧は MediaWiki のもの（GPL）なので、ここには写さず、Composer が入れる Parsoid に付いてくる日本語版の設定から読む。
     *
     * @return array<string, list<string>>
     */
    private static function imageWords(): array
    {
        static $words = null;
        if ($words === null) {
            $file = dirname((string) (new ReflectionClass(Parsoid::class))->getFileName(), 2).'/baseconfig/jawiki.json';
            $site = File::json($file, JSON_THROW_ON_ERROR);
            $words = [];
            foreach ($site['query']['magicwords'] as $word) {
                if (str_starts_with($word['name'], 'img_')) {
                    $words[$word['name']] = $word['aliases'];
                }
            }
        }

        return $words;
    }

    /** 大きさを書かないサムネイルの幅（MediaWiki 1.40 からの既定で、取り込み元も 300px） */
    public function widthOption(): int
    {
        return 300;
    }

    protected function getMagicWords(): array
    {
        $words = parent::getMagicWords();
        foreach (self::imageWords() as $name => $aliases) {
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
        foreach (self::imageWords() as $name => $aliases) {
            $param = array_filter($aliases, fn (string $a) => str_contains($a, '$1'));
            if ($param !== [] && in_array($name, $words, true)) {
                $regexes[$name] = '/^(?:'.implode('|', array_map(fn (string $a) => str_replace('\$1', '(.*?)', preg_quote($a, '/')), $param)).')$/uS';
            }
        }

        return static function (string $text) use ($regexes, $fallback) {
            foreach ($regexes as $name => $regex) {
                if (preg_match($regex, $text, $found) === 1) {
                    // 書き方が複数あれば、当たった組のほかは空になる
                    return ['k' => $name, 'v' => implode('', array_slice($found, 1))];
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
