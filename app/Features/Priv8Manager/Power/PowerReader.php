<?php

namespace App\Features\Priv8Manager\Power;

use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: 頼みの言葉から、管理人の手（PowerActs の形）を読み取る（manager-power）。決まった言い回しだけを読む。
 * どれのことか決められないときは、当て推量で選ばず、ManagerRefused で聞き返す。
 */
final class PowerReader
{
    private const Q = '[「『"“]([^」』"”]+)[」』"”]';

    private const DELETE = '/削除|消して|消去|けして|なくして/u';

    private const FEATURES = [
        'タイムライン' => Feature::Timeline, '日記' => Feature::Diary, 'メッセージ' => Feature::DirectMessage, 'フレンド' => Feature::Friend,
        'トピック' => Feature::GroupTopic, 'イベント' => Feature::GroupEvent, 'リアクション' => Feature::Reactions, 'グループ' => Feature::Group,
    ];

    /** 消せるもの: 言葉 => [モデル, 題の列, 持ち主の列, 消すルート, ルートの引数] */
    private const THINGS = [
        '日記' => [Diary::class, 'title', 'member_id', 'diary.delete', 'diary'],
        'トピック' => [GroupTopic::class, 'name', 'member_id', 'group.topics.delete', 'topic'],
        'イベント' => [GroupEvent::class, 'name', 'member_id', 'group.events.delete', 'event'],
        'フォーム' => ['priv8_forms', 'title', 'owner_id', 'priv8.forms.delete', 'form'],
        'アンケート' => ['priv8_forms', 'title', 'owner_id', 'priv8.forms.delete', 'form'],
        'マップ' => ['priv8_maps', 'title', 'owner_id', 'priv8.maps.delete', 'map'],
    ];

    /** リンクの形 => 上の言葉 */
    private const LINKS = ['diary' => '日記', 'topics' => 'トピック', 'events' => 'イベント', 'forms' => 'フォーム', 'map' => 'マップ'];

    /**
     * @return list<array<string, mixed>>
     *
     * @throws ManagerRefused
     */
    public static function read(string $text, Group $group, Member $by, ?GroupMessage $about): array
    {
        $plain = (string) preg_replace('/'.self::Q.'/u', '「」', $text);
        $group = self::room($text) ?? $group;
        $changes = [
            self::rename($text, $by),
            self::member($text, $plain, $group, $by),
            self::write($text, $by),
            self::site($text, $plain),
            self::joining($plain, $group),
        ];
        $changes = array_values(array_filter($changes));
        if ($changes === [] && preg_match(self::DELETE, $plain) === 1) {
            $changes[] = self::delete($text, $plain, $group, $about);
        }

        return $changes;
    }

    /** 名前が出てくるメンバー（長い名前を先に見る。空白のあるなしは問わない） */
    public static function named(string $text): ?Member
    {
        $text = (string) preg_replace('/\s+/u', '', $text);
        $found = Member::query()->get()->filter(fn (Member $m): bool => mb_strlen((string) $m->name) > 1 && str_contains($text, (string) preg_replace('/\s+/u', '', (string) $m->name)));
        $longest = $found->max(fn (Member $m): int => mb_strlen((string) $m->name));
        $found = $found->filter(fn (Member $m): bool => mb_strlen((string) $m->name) === $longest);
        if ($found->count() > 1) {
            throw new ManagerRefused('同じ名前の人が '.$found->count().' 人いて、どの人か分かりませんでした。');
        }

        return $found->first();
    }

    /** 「写真グループ」「「写真」のチャンネル」のように、名前で言われたグループ（長い名前を先に見る） */
    public static function room(string $text): ?Group
    {
        return Group::query()->get()->sortByDesc(fn (Group $g): int => mb_strlen((string) $g->name))
            ->first(fn (Group $g): bool => (string) $g->name !== '' && ! PrivateChannels::isPrivate((int) $g->getKey())
                && preg_match('/'.preg_quote((string) $g->name, '/').'[」』"”]?\s*(?:という|っていう|の)?\s*(?:グループ|チャンネル|部屋)/u', $text) === 1);
    }

    /**
     * 人や AI のニックネーム（グループの名前は AskReader が読む）
     *
     * @return array<string, mixed>|null
     */
    private static function rename(string $text, Member $by): ?array
    {
        if (preg_match('/^(?<who>.*?)(?<word>ニックネーム|名前|呼び名|表示名)\s*(?:を|は)\s*(?:'.self::Q.'|(?<bare>[^「」『』、。\n]{1,64}?))\s*(?:に|へ)/us', $text, $m) !== 1) {
            return null;
        }
        $who = match (true) {
            preg_match('/(わたし|私|僕|ぼく|俺|おれ|自分)の/u', $m['who']) === 1 => $by,
            preg_match('/管理人|あなた|きみ|君の/u', $m['who']) === 1 => app(ManagerDesk::class)->manager(),
            self::room($text) !== null => null,
            default => self::named($m['who']),
        };
        if ($who === null) {
            if ($m['word'] === '名前') {
                return null; // グループの名前
            }
            throw new ManagerRefused('だれのことか分かりませんでした。表示されている名前のとおりに書いてください。');
        }
        $name = Str::trim(($m[3] ?? '') !== '' ? $m[3] : ($m['bare'] ?? ''));

        return self::power("{$who->name} さんのニックネーム：{$who->name} → {$name}", self::renaming($who, $name), self::renaming($who, (string) $who->name));
    }

    /** @return array<string, mixed> */
    private static function renaming(Member $who, string $name): array
    {
        return ['type' => 'rename', 'id' => (int) $who->getKey(), 'name' => $name];
    }

    /** @return array<string, mixed>|null */
    private static function member(string $text, string $plain, Group $group, Member $by): ?array
    {
        $verb = match (true) {
            preg_match('/退会させ|(アカウント|メンバー)を(削除|消し)/u', $plain) === 1 => 'withdraw',
            preg_match('/ログイン(を|も)?(でき(る|て)|許可|再開)|凍結(を|は)?(解|やめ)|BAN(を|は)?解/ui', $plain) === 1 => 'unban',
            preg_match('/ログイン(を|も)?(でき(な|ない)|止め|禁止|させない)|凍結|BAN/ui', $plain) === 1 => 'ban',
            preg_match('/(SNS|サイト)の?管理者(を|から)?(外|はず|やめ|降ろ)/ui', $plain) === 1 => 'revoke',
            preg_match('/(SNS|サイト)の?管理者に/ui', $plain) === 1 => 'grant',
            preg_match('/副管理者(を|から)?(外|はず|やめ|降ろ)/u', $plain) === 1 => 'demote',
            preg_match('/副管理者に/u', $plain) === 1 => 'appoint',
            preg_match('/(ここ|グループ|チャンネル|部屋)(から|を)?\s*(外して|はずして|追い出|追放|抜けさせ)|追い出して/u', $plain) === 1 => 'drop',
            preg_match('/(ここ|グループ|チャンネル|部屋)に\s*(入れて|いれて|追加|招待)/u', $plain) === 1 => 'add',
            preg_match('/メッセージ|DM|伝えて|送って/ui', $plain) === 1 && preg_match('/送|伝え/u', $plain) === 1 && str_contains($plain, '「」') => 'message',
            preg_match('/ブロック(を|は)?(解|やめ)/u', $plain) === 1 => 'unblock',
            preg_match('/ブロックして/u', $plain) === 1 => 'block',
            preg_match('/フレンド(申請|に)/u', $plain) === 1 => 'friend',
            default => null,
        };
        if ($verb === null) {
            return null;
        }
        $who = self::named($verb === 'message' ? $plain : $text);
        if ($who === null) {
            throw new ManagerRefused('だれのことか分かりませんでした。表示されている名前のとおりに書いてください。');
        }
        [$id, $name, $room] = [(int) $who->getKey(), $who->name.' さん', ['group' => (int) $group->getKey()]];
        $site = fn (string $act): array => ['type' => 'member', 'act' => $act, 'id' => $id];
        $inRoom = fn (string $route, string $param = 'member_id', ?int $as = null): array => self::screen($route, $as ?? self::groupAdmin($group), $room, [$param => $id]);
        $me = (int) $by->getKey();

        return match ($verb) {
            'withdraw' => self::power("{$name}を退会させる（日記・コメント・メッセージも消えます）", $site('withdraw')),
            'ban' => self::power("{$name}がログインできないようにする", $site('ban'), $site('unban')),
            'unban' => self::power("{$name}がまたログインできるようにする", $site('unban'), $site('ban')),
            'grant' => self::power("{$name}を SNS の管理者にする", $site('grant'), $site('revoke')),
            'revoke' => self::power("{$name}を SNS の管理者から外す", $site('revoke'), $site('grant')),
            'appoint' => self::power("{$name}を「{$group->name}」の副管理者にする", $inRoom('group.members.appoint'), $inRoom('group.members.demote')),
            'demote' => self::power("{$name}を「{$group->name}」の副管理者から外す", $inRoom('group.members.demote'), $inRoom('group.members.appoint')),
            'drop' => self::power("{$name}を「{$group->name}」から外す", $inRoom('group.members.drop'), $inRoom('group.members.priv8_add', as: (int) PowerActs::siteAdmin()->getKey())),
            'add' => self::power("{$name}を「{$group->name}」に入れる", $inRoom('group.members.priv8_add', as: (int) PowerActs::siteAdmin()->getKey()), $inRoom('group.members.drop')),
            'message' => self::power("{$name}に、{$by->name} さんから「".self::quoted($text)[0].'」とメッセージを送る', self::screen('message.chat.store', $me, ['member' => $id], ['body' => self::quoted($text)[0]])),
            'block' => self::power("{$name}をブロックする", self::screen('block.add', $me, [], ['target_id' => $id]), self::screen('block.remove.submit', $me, ['member' => $id])),
            'unblock' => self::power("{$name}のブロックをやめる", self::screen('block.remove.submit', $me, ['member' => $id]), self::screen('block.add', $me, [], ['target_id' => $id])),
            'friend' => self::power("{$name}にフレンド申請を送る", self::screen('friend.link', $me, [], ['target_id' => $id]), self::screen('friend.cancel', $me, [], ['target_id' => $id])),
        };
    }

    /**
     * 日記・トピック・タイムラインに書く（頼んだ人の名前で）
     *
     * @return array<string, mixed>|null
     */
    private static function write(string $text, Member $by): ?array
    {
        $me = (int) $by->getKey();
        if (preg_match('/日記\s*'.self::Q.'\s*(?:に|を|で|、)*\s*'.self::Q.'\s*と?\s*(?:書|投稿|載せ)/us', $text, $m) === 1) {
            return self::power("{$by->name} さんの日記「{$m[1]}」を書く（メンバーに公開）\n{$m[2]}",
                self::screen('diary.store', $me, [], ['title' => $m[1], 'body' => $m[2], 'visibility' => 1]),
                self::screen('diary.delete', $me, ['diary' => null]), ['diaries', 'member_id']);
        }
        if (preg_match('/タイムラインに\s*'.self::Q.'\s*と?\s*(?:書|投稿|載せ|つぶや)/us', $text, $m) === 1) {
            return self::power("{$by->name} さんがタイムラインに書く（メンバーに公開）\n{$m[1]}",
                self::screen('timeline.store', $me, [], ['body' => $m[1], 'visibility' => 1]),
                self::screen('timeline.delete', $me, ['timelinePost' => null]), ['timeline_posts', 'member_id']);
        }

        return null;
    }

    /**
     * SNS 全体の設定（管理画面でできること）
     *
     * @return array<string, mixed>|null
     */
    private static function site(string $text, string $plain): ?array
    {
        foreach (['/(?:SNS|サイト)の?(?:名前|名称)を\s*'.self::Q.'/ui' => [SnsSettingKey::SnsName, 'SNS の名前'],
            '/(?:SNS|サイト|ホーム)の?お知らせを\s*'.self::Q.'/ui' => [SnsSettingKey::HomeNotice, 'ホームのお知らせ'],
            '/ログイン(?:画面)?の?(?:文|文章|メッセージ|案内)を\s*'.self::Q.'/u' => [SnsSettingKey::LoginMessage, 'ログイン画面の文']] as $pattern => [$key, $label]) {
            if (preg_match($pattern, $text, $m) === 1) {
                $now = (string) app(SnsSettingService::class)->get($key);

                return self::power("{$label}：".($now === '' ? 'なし' : $now)." → {$m[1]}", self::setting($key, $m[1]), self::setting($key, $now));
            }
        }
        if (preg_match('/('.implode('|', array_keys(self::FEATURES)).')\s*(?:の)?(?:機能)?を\s*(?:(オフ|止め|とめ|使えなく|閉じ|無効)|(オン|使えるよう|再開|開け|有効))/u', $plain, $m) === 1) {
            $on = ($m[3] ?? '') !== '';
            $key = self::FEATURES[$m[1]]->settingKey();
            $now = (bool) app(SnsSettingService::class)->get($key);
            $word = fn (bool $v): string => $v ? 'オン' : 'オフ';

            return self::power("SNS 全体の{$m[1]}の機能：{$word($now)} → {$word($on)}", self::setting($key, $on), self::setting($key, $now));
        }

        return null;
    }

    /**
     * グループへの入り方
     *
     * @return array<string, mixed>|null
     */
    private static function joining(string $plain, Group $group): ?array
    {
        $to = match (true) {
            preg_match('/承認制に|参加.{0,6}承認/u', $plain) === 1 => 'approval',
            preg_match('/(だれ|誰)でも(入|参加)/u', $plain) === 1 => 'open',
            default => null,
        };
        if ($to === null) {
            return null;
        }
        $save = fn (string $policy): array => self::screen('group.save', self::groupAdmin($group), ['id' => (int) $group->getKey()], [
            'name' => $group->name, 'description' => $group->description, 'register_policy' => $policy,
            'topic_read_access' => $group->topic_read_access->slug(), 'topic_post_authority' => $group->topic_post_authority->slug(),
            'group_category_id' => $group->group_category_id, 'is_join_notification_enabled' => $group->is_join_notification_enabled,
        ]);
        $word = ['open' => 'だれでも入れる', 'approval' => '管理者の承認が要る'];
        $now = $group->register_policy->slug();

        return self::power("「{$group->name}」への入り方：{$word[$now]} → {$word[$to]}", $save($to), $save($now));
    }

    /**
     * 消す。リンク・題・返信した書き込み・このグループ、のどれかで指したもの
     *
     * @return array<string, mixed>
     *
     * @throws ManagerRefused
     */
    private static function delete(string $text, string $plain, Group $group, ?GroupMessage $about): array
    {
        if (preg_match('#/('.implode('|', array_keys(self::LINKS)).')/(\d+)#', $text, $m) === 1) {
            return self::deleteThing(self::LINKS[$m[1]], fn ($q) => $q->where('id', (int) $m[2]));
        }
        if (preg_match('#/timeline/(\d+)#', $text, $m) === 1) {
            $post = TimelinePost::query()->find((int) $m[1]) ?? throw new ManagerRefused('そのタイムラインの書き込みは、もうありません。');

            return self::power('タイムラインの「'.self::short((string) $post->body).'」を消す', self::screen('timeline.delete', (int) $post->member_id, ['timelinePost' => (int) $post->getKey()]));
        }
        foreach (array_keys(self::THINGS) as $word) {
            if (preg_match('/'.$word.'(?:の)?\s*'.self::Q.'|'.self::Q.'\s*(?:という|っていう|の)?\s*'.$word.'/u', $text, $m) === 1) {
                $title = $m[1] !== '' ? $m[1] : $m[2];

                return self::deleteThing($word, fn ($q) => $q->where(self::THINGS[$word][1], $title));
            }
        }
        if (preg_match('/(?:グループ|チャンネル)\s*'.self::Q.'|'.self::Q.'\s*(?:という|っていう|の)?\s*(?:グループ|チャンネル)/u', $text, $m) === 1) {
            $title = $m[1] !== '' ? $m[1] : $m[2];

            return self::deleteGroup(Group::query()->where('name', $title)->first() ?? throw new ManagerRefused("「{$title}」というグループはありません。"));
        }
        if (preg_match('/(この|ここの)\s*(グループ|チャンネル|部屋)\s*(を|は|ごと)/u', $plain) === 1
            || (self::room($text) !== null && preg_match('/(グループ|チャンネル|部屋)\s*(を|は|ごと)/u', $plain) === 1)) {
            return self::deleteGroup($group);
        }
        if ($about !== null) {
            return self::power('「'.self::short((string) $about->body).'」という書き込みを消す', self::screen('group.talk.delete', (int) ($about->member_id ?? self::groupAdmin($about->group ?? $group)),
                ['group' => (int) $about->group_id, 'message' => (int) $about->getKey()]));
        }

        throw new ManagerRefused('どれを消すのか分かりませんでした。'.(ManagerRoom::enabled() ? '消したいもののリンクを貼ってください。' : '消したい書き込みに返信で頼むか、リンクを貼ってください。').'「日記「題」を消して」のようにも頼めます。');
    }

    /** @return array<string, mixed> */
    private static function deleteThing(string $word, callable $where): array
    {
        [$from, $title, $owner, $route, $param] = self::THINGS[$word];
        $table = is_subclass_of($from, Model::class) ? (new $from)->getTable() : $from;
        $found = $where(DB::table($table))->limit(2)->get(['id', $title.' as title', $owner.' as owner']);
        if ($found->count() !== 1) {
            throw new ManagerRefused($found->isEmpty() ? "その{$word}は見つかりませんでした。" : "同じ題の{$word}がいくつもあります。リンクを貼ってください。");
        }
        $thing = $found->first();
        $by = Member::query()->whereKey($thing->owner)->value('name');

        return self::power("{$word}「{$thing->title}」（".($by ?? '退会した人').'）を消す', self::screen($route, (int) ($thing->owner ?? PowerActs::siteAdmin()->getKey()), [$param => (int) $thing->id]));
    }

    /** @return array<string, mixed> */
    private static function deleteGroup(Group $group): array
    {
        $count = GroupMessage::query()->where('group_id', $group->getKey())->count();

        return self::power("グループ「{$group->name}」を、中身ごと消す（メンバー {$group->members()->count()} 人、書き込み {$count} 件、トピックとイベントも）",
            self::screen('group.delete', self::groupAdmin($group), ['group' => (int) $group->getKey()]));
    }

    private static function groupAdmin(Group $group): int
    {
        $id = GroupMember::query()->where('group_id', $group->getKey())->get()
            ->first(fn (GroupMember $m): bool => $m->role->slug() === 'admin')?->member_id;

        return (int) ($id ?? throw new ManagerRefused('このグループには管理者がいません。'));
    }

    /**
     * @param  array<string, mixed>  $do
     * @param  array<string, mixed>|null  $undo  元に戻す手。無ければ「元に戻せない」と見せる
     * @param  array{0: string, 1: string}|null  $made
     * @return array<string, mixed>
     */
    private static function power(string $line, array $do, ?array $undo = null, ?array $made = null): array
    {
        return ['kind' => 'power', 'value' => $line, 'do' => $do, 'undo' => $undo] + ($made === null ? [] : ['made' => $made]);
    }

    /** @return array<string, mixed> */
    private static function screen(string $route, int $as, array $params = [], array $input = []): array
    {
        return ['type' => 'screen', 'route' => $route, 'as' => $as, 'params' => $params, 'input' => $input];
    }

    /** @return array<string, mixed> */
    private static function setting(SnsSettingKey $key, mixed $value): array
    {
        return ['type' => 'setting', 'key' => $key->value, 'value' => $value];
    }

    /** @return list<string> */
    private static function quoted(string $text): array
    {
        preg_match_all('/'.self::Q.'/u', $text, $m);

        return $m[1];
    }

    private static function short(string $body): string
    {
        $body = Str::trim((string) preg_replace('/\s+/u', ' ', $body));

        return mb_strlen($body) > 40 ? mb_substr($body, 0, 40).'…' : $body;
    }
}
