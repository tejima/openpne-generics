<?php

namespace App\Features\Priv8Stock\Actions;

use App\Features\Priv8Stock\StockFile;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockPublicList;
use App\Features\Priv8Stock\StockRevision;
use App\Features\Priv8Stock\StockTitle;
use App\Files\FileUploader;
use App\Models\Member;
use App\Outbound\SafeHttpFetcher;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * priv8: よその MediaWiki のページを取り込む（priv8-stock-bj-import、2026-12-12）。公開の API（api.php）から、
 * 全ページの今の本文（版の履歴は取らない）と全部の画像を読む。
 *
 * - 名前空間はこの Stock の名前にそろえる（トーク: → ノート:、Template: → テンプレート: など、StockTitle）
 * - 取り込み元のメインページはこの Stock のメインページにし、元の名前は転送のページにする
 * - 各ページの版は1つで、利用者は指定のメンバー、日時は取り込み元の最終更新。要約に取り込み元の最終更新者を書く
 * - MediaWiki: の名前空間（画面の文言）は取り込まない
 */
class ImportMediaWiki
{
    private const MAX_API_BYTES = 32 * 1024 * 1024;

    private const MAX_FILE_BYTES = 64 * 1024 * 1024;

    private string $api;

    public function __construct(private readonly FileUploader $uploader, private readonly SafeHttpFetcher $fetcher) {}

    /**
     * @param  Closure(string): void  $log
     * @return array{pages: int, skipped: int, files: int, fileErrors: int}
     */
    public function run(string $sourceUrl, Member $member, bool $replace, bool $withFiles, Closure $log): array
    {
        $this->api = rtrim($sourceUrl, '/').'/api.php';
        $host = (string) parse_url($sourceUrl, PHP_URL_HOST);

        $info = $this->get(['action' => 'query', 'meta' => 'siteinfo', 'siprop' => 'general|namespaces'])['query'];
        $mainPage = (string) $info['general']['mainpage'];
        // メインページが転送なら、転送先が本当のメインページ（転送のページそのものは取り込まない）
        $mainAlias = null;
        $resolved = $this->get(['action' => 'query', 'titles' => $mainPage, 'redirects' => 1])['query']['redirects'][0]['to'] ?? null;
        if (is_string($resolved) && $resolved !== $mainPage) {
            [$mainAlias, $mainPage] = [$mainPage, $resolved];
        }
        /** @var array<int, string> $sourceNames */
        $sourceNames = [];
        foreach ($info['namespaces'] as $ns) {
            $sourceNames[(int) $ns['id']] = (string) $ns['*'];
        }

        $stats = ['pages' => 0, 'skipped' => 0, 'files' => 0, 'fileErrors' => 0];
        foreach ($sourceNames as $nsId => $nsName) {
            if ($nsId < 0 || $nsId === 8 || $nsId === 9) {
                continue;
            }
            $params = [
                'action' => 'query', 'generator' => 'allpages', 'gapnamespace' => $nsId, 'gaplimit' => 50,
                'prop' => 'revisions', 'rvprop' => 'content|timestamp|user', 'rvslots' => 'main',
            ];
            do {
                $body = $this->get($params);
                foreach ($body['query']['pages'] ?? [] as $p) {
                    $rev = $p['revisions'][0] ?? null;
                    if ($rev === null) {
                        continue;
                    }
                    $title = $this->localTitle((string) $p['title'], $nsId, $nsName, $mainPage);
                    // 取り込み元に「メインページ」という別のページ（ふつうはメインページへの転送）があっても、メインページを上書きしない
                    if ((string) $p['title'] === $mainAlias || ($title === StockTitle::MAIN_PAGE && (string) $p['title'] !== $mainPage)) {
                        continue;
                    }
                    $content = (string) ($rev['slots']['main']['*'] ?? $rev['slots']['main']['content'] ?? '');
                    $summary = sprintf('%s から取り込み（元の最終更新: %s %s）', $host, Carbon::parse($rev['timestamp'])->setTimezone('Asia/Tokyo')->format('Y-m-d H:i'), $rev['user'] ?? '');
                    $done = $this->savePage($title, $content, $summary, Carbon::parse($rev['timestamp']), $member, $replace);
                    $done ? $stats['pages']++ : $stats['skipped']++;
                }
                $log("名前空間 {$nsId}（{$nsName}）: これまで {$stats['pages']} ページ");
                $params = array_merge($params, $body['continue'] ?? []);
            } while (isset($body['continue']));
        }

        // 元のメインページの名前は転送にする（[[Main Page]] のリンクが切れないように）
        if ($mainPage !== StockTitle::MAIN_PAGE) {
            $this->savePage(StockTitle::normalize($mainPage), '#REDIRECT [['.StockTitle::MAIN_PAGE.']]', $host.' のメインページの名前', now(), $member, $replace);
        }

        if ($withFiles) {
            $params = ['action' => 'query', 'list' => 'allimages', 'aiprop' => 'url|mime|size|timestamp', 'ailimit' => 50];
            do {
                $body = $this->get($params);
                foreach ($body['query']['allimages'] ?? [] as $img) {
                    try {
                        try {
                            $saved = $this->saveFile((string) $img['name'], (string) $img['url'], (string) ($img['mime'] ?? ''), $member, $replace);
                        } catch (Throwable $e) {
                            // SNS の画素数の上限を超える大きな画像は、取り込み元が作る縮小版（幅 2560px）にする
                            $thumb = $this->thumbUrl((string) $img['name']);
                            if ($thumb === null) {
                                throw $e;
                            }
                            $saved = $this->saveFile((string) $img['name'], $thumb, (string) ($img['mime'] ?? ''), $member, $replace);
                            $log('大きな画像は縮小版にした: '.$img['name']);
                        }
                        $saved ? $stats['files']++ : null;
                    } catch (Throwable $e) {
                        $stats['fileErrors']++;
                        $log('画像を取り込めなかった: '.$img['name'].'（'.$e->getMessage().'）');
                    }
                }
                $log("画像: これまで {$stats['files']} 枚");
                $params = array_merge($params, $body['continue'] ?? []);
            } while (isset($body['continue']));
        }

        return $stats;
    }

    private function thumbUrl(string $name): ?string
    {
        $pages = $this->get(['action' => 'query', 'titles' => 'File:'.$name, 'prop' => 'imageinfo', 'iiprop' => 'url', 'iiurlwidth' => 2560])['query']['pages'] ?? [];
        $info = array_values($pages)[0]['imageinfo'][0] ?? null;

        return isset($info['thumburl']) && $info['thumburl'] !== ($info['url'] ?? null) ? (string) $info['thumburl'] : null;
    }

    /** 取り込み元の題 → この Stock の題 */
    private function localTitle(string $title, int $nsId, string $nsName, string $mainPage): string
    {
        if ($nsId === 0) {
            return $title === $mainPage ? StockTitle::MAIN_PAGE : StockTitle::normalize($title);
        }
        $rest = str_starts_with($title, $nsName.':') ? substr($title, strlen($nsName) + 1) : $title;
        $local = StockTitle::NAMESPACE_NAMES[$nsId] ?? $nsName;

        return StockTitle::normalize($local.':'.$rest);
    }

    private function savePage(string $title, string $content, string $summary, Carbon $at, Member $member, bool $replace): bool
    {
        // 取り込んだページは全部非公開。よその Wiki に「公開ページの一覧」があっても、公開を決めさせない
        if (! StockTitle::isValid($title) || StockPublicList::isList($title)) {
            return false;
        }

        return DB::transaction(function () use ($title, $content, $summary, $at, $member, $replace) {
            $page = StockPage::query()->where('title', $title)->first();
            if ($page !== null && ! $replace) {
                return false;
            }
            $page?->delete();
            $page = StockPage::query()->create([
                'title' => $title,
                'content' => $content,
                'created_by' => $member->getKey(),
            ]);
            $revision = StockRevision::query()->create([
                'page_id' => $page->id,
                'parent_id' => null,
                'member_id' => $member->getKey(),
                'content' => $content,
                'summary' => mb_substr($summary, 0, 495),
                'size' => strlen($content),
                'created_at' => $at,
            ]);
            $page->latest_revision_id = $revision->id;
            $page->created_at = $at;
            $page->updated_at = $at;
            $page->save();
            StockPublicList::forget($member, $title);

            return true;
        });
    }

    private function saveFile(string $name, string $url, string $mime, Member $member, bool $replace): bool
    {
        $name = StockTitle::fileName('ファイル:'.$name) ?? $name;
        $existing = StockFile::query()->where('name', $name)->first();
        if ($existing !== null && ! $replace) {
            return false;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'stock');
        if ($tmp === false) {
            throw new RuntimeException('一時ファイルを作れない');
        }
        try {
            $response = $this->fetcher->get($url, self::MAX_FILE_BYTES);
            if ($response->status !== 200 || $response->truncated) {
                throw new RuntimeException('HTTP '.$response->status.($response->truncated ? '（大きすぎる）' : ''));
            }
            file_put_contents($tmp, $response->body);
            $file = $this->uploader->store(new UploadedFile($tmp, $name, $mime ?: null, null, true), StockFile::RELATED_TYPE, null);
        } finally {
            @unlink($tmp);
        }

        $existing?->delete();
        StockFile::query()->create(['name' => $name, 'file_id' => $file->id, 'uploaded_by' => $member->getKey()]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function get(array $params): array
    {
        $url = $this->api.'?'.http_build_query($params + ['format' => 'json', 'formatversion' => 1]);
        for ($try = 1; ; $try++) {
            try {
                $response = $this->fetcher->get($url, self::MAX_API_BYTES);
                if ($response->status !== 200 || $response->truncated) {
                    throw new RuntimeException('API '.$response->status);
                }

                return (array) json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable $e) {
                if ($try >= 3) {
                    throw $e;
                }
                usleep(1_000_000 * $try);
            }
        }
    }
}
