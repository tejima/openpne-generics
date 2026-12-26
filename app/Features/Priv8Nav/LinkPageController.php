<?php

namespace App\Features\Priv8Nav;

use App\Features\Priv8Nav\Actions\SaveLinkPage;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * priv8: ナビの「リンク集」とトップの「SNSリンク集」を書く画面（/priv8/links/{key}）。見て書けるのは管理者だけ。
 * 元は Stock（ドキュメント）の特別なページで、そちらを外したときに、ここだけの小さな画面にした（wiki-to-stock）。
 */
class LinkPageController extends Controller
{
    private const MAX_CHARS = 20_000;

    public function edit(Request $request, string $key): Response
    {
        $member = $this->administrator($request);
        $links = LinkPages::BY_KEY[$key];
        $page = $links::page();

        return Inertia::render('priv8/link-page', [
            'pageKey' => $key,
            'pages' => array_map(fn (string $k): array => ['key' => $k, 'title' => LinkPages::BY_KEY[$k]::TITLE], LinkPages::keys()),
            'place' => $key === TopLinks::SYSTEM_KEY ? 'トップページ' : 'メニュー',
            'body' => self::plain(LinkMarkdown::fromDoc($page->body())),
            'version' => $page->version ?? 1,
            'report' => $links::report($page, $member),
        ]);
    }

    public function save(Request $request, string $key, SaveLinkPage $save): RedirectResponse
    {
        $member = $this->administrator($request);
        $data = $request->validate([
            'body' => ['present', 'nullable', 'string', 'max:'.self::MAX_CHARS],
            'version' => ['required', 'integer'],
        ]);
        $save($member, $key, (string) ($data['body'] ?? ''), (int) $data['version']);

        return redirect()->route('priv8.links.edit', $key);
    }

    /** 打つ人に見せる形。「#名前」や名前の中の _ は、そのままでも見出しや斜体に読まれないので、\ を外す */
    private static function plain(string $markdown): string
    {
        return (string) preg_replace(['/\\\\#(?=[^\s#])/u', '/(?<=[\p{L}\p{N}])\\\\_(?=[\p{L}\p{N}])/u'], ['#', '_'], $markdown);
    }

    private function administrator(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member && $member->isAdministrator(), 404);

        return $member;
    }
}
