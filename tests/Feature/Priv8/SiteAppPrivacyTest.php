<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use FilesystemIterator;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * priv8: サイトごとに足すアプリ（app/Site）が、メンバーの決めた公開設定を抜けないこと（2026-12-27）。.agents/skills/openpne-app の原則 4 の見張り。
 *
 * 人や書き込みのデータを、公開範囲とブロックを見ている口を通さずに引いているファイルを見つける。目の粗い見張りなので、
 * 通ったから守れているとは限らない。落ちたら、ここを直すのではなく、アプリの側を wiring.md の表の口に替える。
 */
class SiteAppPrivacyTest extends TestCase
{
    /** 直に触れてはいけないもの => 代わりに使う口 */
    private const NEVER = [
        '~[\'"](?:member_profiles|profiles|member_preferences)\b~' => 'ShowProfile・VisibleBirthday・VisibleAge',
        '~\bMemberProfile::|memberProfiles\b|->preference\(|\bMemberPreference::~' => 'ShowProfile・VisibleBirthday・VisibleAge',
        '~[\'"](?:friendships|group_members|member_blocks)\b|\bGroupMember::|->friendships\b~' => 'KitAudience・ListFriends・GroupMembership',
        '~[\'"](?:diaries|timeline_posts|group_messages|group_topics|group_events|direct_messages)\b~' => 'PostScope などの、見る人を渡す口',
        '~\bDirectMessage(?:Recipient|File)?::~' => '使わない（ダイレクトメッセージはアプリから読まない）',
        '~withoutGlobalScopes?\b|PrivateChannels::revealing~' => '使わない（隠してあるグループが見えてしまう）',
        '~->(?:email|profile_visibility|last_login_at)\b~' => '使わない（本人の設定に関わらず、ほかの人に見せない）',
    ];

    private const AUTHOR_GATE = '~PostAccess::(?:canView|canAnswer)\(|PostScope::(?:readable|open|friends|by)\(~';

    private const GROUP_GATE = '~PostAccess::(?:canView|canViewBoard|canPost|canAnswer)\(|PostScope::(?:readable|boards)\(~';

    /** 引いてよいが、同じファイルで「見てよいか」を聞いていること */
    private const ASK_FIRST = [
        '~\bDiary::~' => self::AUTHOR_GATE,
        '~\bTimelinePost::~' => self::AUTHOR_GATE,
        '~\bGroupMessage::~' => self::GROUP_GATE,
        '~\bGroupTopic::~' => self::GROUP_GATE,
        '~\bGroupEvent::~' => self::GROUP_GATE,
    ];

    public function test_足したアプリは_公開設定を見る口からデータを引く(): void
    {
        $files = [...$this->phpFilesUnder(app_path('Site')), ...$this->phpFilesUnder(base_path('.agents/skills/openpne-app/example/app/Site'))];
        $this->assertGreaterThan(5, count($files), '見張る相手が見つからない');

        $found = [];
        foreach ($files as $file) {
            foreach (self::offences((string) file_get_contents($file)) as $offence) {
                $found[] = str_replace(base_path().'/', '', $file).': '.$offence;
            }
        }
        $this->assertSame([], $found, '公開設定を見ずにデータを引いている（.agents/skills/openpne-app/references/wiring.md「SNS のデータを引くとき」）');
    }

    public function test_足したアプリの画面は_ログインした人だけに開く(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'site.') && str_starts_with($route->getActionName(), 'App\\Site\\')
                && ! in_array('auth', $route->gatherMiddleware(), true)) {
                $open[] = $route->uri();
            }
        }
        $this->assertSame([], $open);
    }

    #[DataProvider('leaks')]
    public function test_抜け道を見つける(string $code, bool $leaks): void
    {
        $this->assertSame($leaks, self::offences("<?php\n".$code) !== []);
    }

    /** @return array<string, array{string, bool}> */
    public static function leaks(): array
    {
        return [
            'プロフィールの表を直に' => ['DB::table("member_profiles")->get();', true],
            '別名を付けて直に' => ["DB::table('member_profiles as p')->get();", true],
            'つながりの表を直に' => ["DB::table('friendships')->count();", true],
            '日記を、聞かずに' => ['$n = Diary::query()->count();', true],
            '日記を、聞いてから' => ['$d = Diary::find(1); abort_unless(PostAccess::canView($me, $d), 404);', false],
            '日記を、グループの口で聞いて' => ['$d = Diary::find(1); abort_unless(PostAccess::canViewBoard($g, $me), 404);', true],
            'メールアドレス' => ['return $member->email;', true],
            '隠したグループ' => ['Group::withoutGlobalScopes()->get();', true],
            '説明の中の言葉' => ["// 'friendships' は触らない\n\$a = 1;", false],
            '見る人を渡す口' => ['$f = app(ShowProfile::class)($viewer, $owner, "ja");', false],
        ];
    }

    /** @return list<string> */
    private static function offences(string $source): array
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
        $found = [];
        foreach (self::NEVER as $pattern => $instead) {
            if (preg_match($pattern, $code, $m) === 1) {
                $found[] = "{$m[0]} → {$instead}";
            }
        }
        foreach (self::ASK_FIRST as $pattern => $access) {
            if (preg_match($pattern, $code, $m) === 1 && preg_match($access, $code) !== 1) {
                $found[] = "{$m[0]} を、見てよいかを聞かずに引いている";
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function phpFilesUnder(string $dir): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
