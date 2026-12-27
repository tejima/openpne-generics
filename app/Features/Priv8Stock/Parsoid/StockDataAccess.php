<?php

namespace App\Features\Priv8Stock\Parsoid;

use App\Features\Priv8Stock\StockFile;
use App\Features\Priv8Stock\StockMagic;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockPublicList;
use App\Features\Priv8Stock\StockRenderer;
use App\Features\Priv8Stock\StockTitle;
use Wikimedia\Parsoid\Config\PageConfig;
use Wikimedia\Parsoid\Config\PageContent;
use Wikimedia\Parsoid\Config\SiteConfig;
use Wikimedia\Parsoid\Core\ContentMetadataCollector;
use Wikimedia\Parsoid\Core\LinkTarget;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;
use Wikimedia\Parsoid\Fragments\PFragment;
use Wikimedia\Parsoid\Fragments\WikitextPFragment;
use Wikimedia\Parsoid\Mocks\MockDataAccess;
use Wikimedia\Parsoid\Mocks\MockPageContent;

/**
 * priv8: Parsoid が MediaWiki に尋ねること（ページはあるか、テンプレートの中身）に priv8 の Stock の表から答える。
 * 答えない残り（ログ・統計）は Parsoid の Mock のままにする。
 */
class StockDataAccess extends MockDataAccess
{
    /** @var array<string, bool> 題 => あるか（1回の表示の間だけ覚える） */
    private array $exists = [];

    /** @param  bool  $membersVisible  SNS の参加者だけのページ（テンプレート）を読めるか */
    public function __construct(SiteConfig $siteConfig, private readonly bool $membersVisible)
    {
        parent::__construct($siteConfig, []);
    }

    public function getPageInfo($pageConfigOrTitle, array $titles, bool $defaultLinkCaption = false): array
    {
        $normalized = [];
        foreach ($titles as $title) {
            $normalized[$title] = StockTitle::normalize((string) $title);
        }
        $unknown = array_values(array_filter(array_unique($normalized), fn (string $t) => ! array_key_exists($t, $this->exists)));
        if ($unknown !== []) {
            $found = StockPage::query()->whereIn('title', $unknown)->pluck('title')->all();
            foreach ($unknown as $t) {
                $this->exists[$t] = in_array($t, $found, true);
            }
        }

        $ret = [];
        foreach ($normalized as $title => $norm) {
            // 利用者:12・グループ:3 は SNS のメンバー・グループへのリンク（StockRenderer が書き換える）なので、赤くしない
            $known = $this->exists[$norm] || StockRenderer::snsTarget($norm) !== null || StockTitle::isSpecial($norm);
            $ret[$title] = [
                'pageId' => $known ? 1 : null,
                'revId' => $known ? 1 : null,
                'missing' => ! $known,
                'known' => $known,
                'redirect' => false,
                'linkclasses' => [],
            ];
        }

        return $ret;
    }

    public function getFileInfo(PageConfig $pageConfig, array $files): array
    {
        $names = array_map(fn (array $f) => StockTitle::fileName('ファイル:'.$f[0]) ?? (string) $f[0], $files);
        $found = StockFile::query()->whereIn('name', array_unique($names))->with('file')->get()->keyBy('name');

        $ret = [];
        foreach ($files as $i => $f) {
            $stockFile = $found->get($names[$i]);
            $file = $stockFile?->file;
            if ($file === null) {
                $ret[] = null;

                continue;
            }
            $width = (int) ($file->width ?? 0);
            $height = (int) ($file->height ?? 0);
            $url = StockFile::url($stockFile->name);
            $info = [
                'size' => (int) $file->byte_size,
                'width' => $width ?: false,
                'height' => $height ?: false,
                'url' => $url,
                'descriptionurl' => StockTitle::url('ファイル:'.$stockFile->name),
                'mediatype' => str_starts_with((string) $file->type, 'image/') ? 'BITMAP' : 'UNKNOWN',
                'mime' => (string) $file->type,
                'mustRender' => false,
                'badFile' => false,
            ];
            // 縮めて出す大きさ（画像は縮めずに送り、幅と高さだけ指定する）
            $dims = $f[1] ?? [];
            $want = isset($dims['width']) ? (int) $dims['width'] : null;
            $wantH = isset($dims['height']) ? (int) $dims['height'] : null;
            if (($want || $wantH) && $width > 0 && $height > 0) {
                $scale = min($want ? $want / $width : INF, $wantH ? $wantH / $height : INF, 1);
                $info['thumburl'] = $url;
                $info['thumbwidth'] = max(1, (int) round($width * $scale));
                $info['thumbheight'] = max(1, (int) round($height * $scale));
            }
            $ret[] = $info;
        }

        return $ret;
    }

    public function fetchTemplateSource(PageConfig $pageConfig, LinkTarget $title): ?PageContent
    {
        $prefix = StockTitle::NAMESPACE_NAMES[$title->getNamespace()] ?? null;
        $full = StockTitle::normalize(($prefix !== null ? $prefix.':' : '').$title->getText());
        $page = StockPage::query()->where('title', $full)->first(['id', 'content']);
        if ($page === null || (! $this->membersVisible && ! StockPublicList::isPublic($page))) {
            return null;
        }

        $current = $pageConfig->getLinkTarget();
        $currentPrefix = StockTitle::NAMESPACE_NAMES[$current->getNamespace()] ?? null;

        return new MockPageContent(['main' => StockMagic::expand((string) $page->content, ($currentPrefix !== null ? $currentPrefix.':' : '').$current->getText())]);
    }

    public function fetchTemplateData(PageConfig $pageConfig, LinkTarget $title): ?array
    {
        return null;
    }

    public function preprocessWikitext(PageConfig $pageConfig, ContentMetadataCollector $metadata, $wikitext)
    {
        // テンプレートは Parsoid が自分で展開する（nativeTemplateExpansion）。ここに来たものはそのまま返す
        $text = is_string($wikitext) ? $wikitext : $wikitext->killMarkers();

        return WikitextPFragment::newFromWt($text, null);
    }

    public function parseWikitextWithTitle(
        PageConfig $pageConfig,
        ContentMetadataCollector $metadata,
        string|PFragment $wikitext,
        ?LinkTarget $titleOverride = null,
        ?ParsoidExtensionAPI $extApi = null,
    ): string {
        // 知らない拡張のタグは字のまま出す
        $text = is_string($wikitext) ? $wikitext : $wikitext->killMarkers();

        return htmlspecialchars($text, ENT_QUOTES);
    }

    public function logLinterData(PageConfig $pageConfig, array $lints): void {}
}
