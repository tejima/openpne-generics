<?php

namespace App\Features\Priv8Manager\Reader;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\Actions\AddMessageReaction;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Look\LookStyle;
use App\Features\Priv8Manager\Drawing\SvgPainter;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Mcp\ProposeChangeTool;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Power\ManagerPower;
use App\Features\Priv8Manager\Power\PowerActs;
use App\Features\Priv8Manager\Site\AppChanges;
use App\Features\Priv8Manager\Site\PictureChanges;
use App\Features\Priv8Manager\Site\PictureReader;
use App\Features\Priv8Manager\Welcome\WelcomeTour;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8Site\SiteApps;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * priv8: 決まった言い方では読めない頼みを、サーバーの外の Claude に読んでもらう（manager-reader、2026-12-25）。
 *
 * サーバーの外の係が、SSH で priv8:manager:read を呼んで取りに来る。サーバーから外の係へはつながない。
 * Claude にできるのは、読む（look）・話す（say）・「こう変えます」と出す（propose）の 3 つだけ。変わるのは、頼んだ人が「やる」を押したとき。
 */
class ManagerReader
{
    private const ALIVE = 'priv8:manager-reader:alive';

    /** この秒数、係が来なければ、止まっているとみなす */
    private const ALIVE_SECONDS = 120;

    /** 受け取ってから答えが来るのを待つ分数 */
    private const ANSWER_MINUTES = 5;

    /** 描いた図のもとを、書き込みの番号で取っておく */
    private const DRAWING = 'priv8:manager-drawing:';

    private const DRAWING_DAYS = 30;

    /** 係が止まっている間の頼みを、取っておく時間 */
    private const KEEP_HOURS = 24;

    public function __construct(private readonly CreateGroupMessage $post, private readonly AddMessageReaction $react) {}

    public static function alive(): bool
    {
        return ManagerPower::on() && Cache::has(self::ALIVE);
    }

    /** 順番待ちに入れ、読んでいる印（👀）を付ける */
    public function ask(Group $group, GroupMessage $message, Member $requester, Member $manager): void
    {
        ManagerRead::query()->create([
            'group_id' => $group->getKey(), 'manager_id' => $manager->getKey(), 'requester_id' => $requester->getKey(),
            'message_id' => $message->getKey(), 'status' => ManagerRead::WAITING,
        ]);
        try {
            ($this->react)($manager, $message, '👀');
        } catch (Throwable $e) {
            report($e); // 印が付かなくても、読むのは続ける
        }
    }

    /**
     * 係が来た。次の頼みを渡す（無ければ null）
     *
     * @return array<string, mixed>|null
     */
    public function next(): ?array
    {
        if (! ManagerPower::on()) {
            return null;
        }
        Cache::put(self::ALIVE, true, self::ALIVE_SECONDS + self::ANSWER_MINUTES * 60);
        $this->giveUpOld();
        $read = DB::transaction(function (): ?ManagerRead {
            $read = ManagerRead::query()->where('status', ManagerRead::WAITING)->orderBy('id')->lockForUpdate()->first();
            $read?->update(['status' => ManagerRead::TAKEN, 'taken_at' => now()]);

            return $read;
        });
        if ($read === null) {
            Cache::put(self::ALIVE, true, self::ALIVE_SECONDS);

            return null;
        }

        return self::seeing($read, fn (): ?array => $this->job($read));
    }

    /**
     * オーナーと管理人だけの管理人室（OwnerRoom）は隠した部屋なので、そこの頼みは管理人の目で読む
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private static function seeing(ManagerRead $read, callable $do): mixed
    {
        if ((int) $read->group_id !== OwnerRoom::id()) {
            return $do();
        }
        SecretRooms::actAs($read->manager);
        try {
            return $do();
        } finally {
            SecretRooms::actAs(null);
        }
    }

    /** @return array<string, mixed>|null 係に渡す 1 件 */
    private function job(ManagerRead $read): ?array
    {
        $message = GroupMessage::query()->find($read->message_id);
        if ($message === null || $read->group === null || $read->requester === null) {
            $read->update(['status' => ManagerRead::FAILED]);

            return null;
        }

        $admins = GroupMember::query()->where('role', GroupRole::Admin->value)->pluck('member_id', 'group_id')->all();

        return [
            'id' => (int) $read->getKey(),
            'now' => CarbonImmutable::now('Asia/Tokyo')->isoFormat('YYYY-MM-DD HH:mm (ddd)').' Asia/Tokyo',
            'requester' => ['id' => (int) $read->requester->getKey(), 'name' => $read->requester->name],
            'manager' => ['id' => (int) $read->manager_id, 'name' => $read->manager?->name],
            'group' => ['id' => (int) $read->group->getKey(), 'name' => $read->group->name, 'description' => $read->group->description,
                'members' => GroupMember::query()->where('group_id', $read->group_id)->join('members', 'members.id', '=', 'group_members.member_id')->limit(100)
                    ->get(['members.id', 'members.name', 'group_members.role'])->map(fn (GroupMember $m): array => ['id' => (int) $m->getAttribute('id'), 'name' => $m->getAttribute('name'), 'role' => $m->role->slug()])->all()],
            'request' => $this->line($message),
            'replied_to' => $message->in_reply_to_id === null ? null : (($to = GroupMessage::query()->find($message->in_reply_to_id)) === null ? null : $this->line($to)),
            'before' => GroupMessage::query()->where('group_id', $read->group_id)->where('id', '<', $message->getKey())->orderByDesc('id')->limit(20)->get()
                ->reverse()->map(fn (GroupMessage $m): array => $this->line($m))->values()->all(),
            'groups' => Group::query()->with('category')->orderBy('id')->limit(200)->get()->reject(fn (Group $g): bool => SecretRooms::closed((int) $g->getKey()))
                ->map(fn (Group $g): array => ['id' => (int) $g->getKey(), 'name' => $g->name, 'icon' => GroupIcon::of((int) $g->getKey()), 'admin' => $admins[$g->getKey()] ?? null,
                    'description' => mb_substr((string) $g->description, 0, 80)])->values()->all(),
            'can' => ManagerDesk::help(),
            'drawing' => $this->drawing($message),
            'look' => Look::enabled() ? ['now' => Look::currentSpec() ?? Look::PLAIN, 'trying' => Look::trial($read->requester)['spec'] ?? null, 'patterns' => LookStyle::PATTERNS] : null,
            'more' => [...self::more(ManagerRoom::takes($read->group), (int) $read->group_id === OwnerRoom::id()), ...WelcomeTour::context($read->requester, $message)],
            'site' => rtrim((string) config('app.url'), '/'),
            'screens' => PowerCatalog::screens(),
            'site_admin_id' => (int) PowerActs::siteAdmin()->getKey(),
            'settings' => self::settings(),
            'tables' => PowerTables::map(),
        ];
    }

    /**
     * 読む。見られない問い合わせは、わけを返す（全体は止めない）
     *
     * @param  list<mixed>  $queries
     * @return list<array<string, mixed>>
     */
    public function look(int $id, array $queries): array
    {
        $this->taken($id);

        return array_map(function (mixed $query): array {
            try {
                return ['query' => $query, 'rows' => PowerTables::look((array) $query)];
            } catch (ManagerRefused $e) {
                return ['query' => $query, 'error' => $e->getMessage()];
            }
        }, array_slice($queries, 0, 10));
    }

    /**
     * 答えを会話に出す。say だけなら話し、changes があれば「こう変えます」と見せる
     *
     * @param  array<string, mixed>  $answer
     *
     * @throws ManagerRefused 出せない手だった（係は、わけを添えて Claude に 1 度だけ直してもらう）
     */
    public function answer(int $id, array $answer): void
    {
        $read = $this->taken($id);
        self::seeing($read, fn () => $this->put($read, $answer));
    }

    /**
     * @param  array<string, mixed>  $answer
     *
     * @throws ManagerRefused
     */
    private function put(ManagerRead $read, array $answer): void
    {
        $message = GroupMessage::query()->find($read->message_id);
        if ($message === null || $read->group === null || $read->manager === null || $read->requester === null) {
            $read->update(['status' => ManagerRead::FAILED]);

            return;
        }
        $say = mb_substr(Str::trim((string) ($answer['say'] ?? '')), 0, 3500);
        [$changes, $pictures] = [[], []];
        $svg = collect((array) ($answer['changes'] ?? []))->map(fn (mixed $c): mixed => ((array) $c)['svg'] ?? null)->filter(fn (mixed $s): bool => is_string($s))->last();
        foreach (array_slice((array) ($answer['changes'] ?? []), 0, 6) as $change) {
            $change = (array) $change;
            if (($change['kind'] ?? null) === 'look') {
                $changes[] = ['kind' => 'look', 'value' => mb_substr(Str::trim((string) ($change['value'] ?? '')), 0, 60), 'spec' => Look::spec((array) ($change['look'] ?? []))];

                continue;
            }
            if (($change['kind'] ?? null) === 'image') {
                $changes[] = app(PictureReader::class)->answer($change, $read->group);

                continue;
            }
            if (($change['kind'] ?? null) === 'draw') {
                if (! PictureChanges::enabled()) {
                    throw new ManagerRefused('いまは、絵を描けません。');
                }
                $pictures[] = PictureChanges::upload(SvgPainter::png((string) ($change['svg'] ?? '')), 'image/png');

                continue;
            }
            if (($change['kind'] ?? null) === 'app') {
                if (! isset(SiteApps::APPS[$change['app'] ?? '']) || ! is_bool($change['on'] ?? null)) {
                    throw new ManagerRefused('app は '.implode('・', array_keys(SiteApps::APPS)).' のどれか、on は true か false です。');
                }
                $changes[] = AppChanges::change($change['app'], $change['on']);

                continue;
            }
            if (isset($change['do'])) {
                $changes[] = PowerCatalog::change($change, $read->requester);

                continue;
            }
            $room = isset($change['group']) ? (int) $change['group'] : null;
            if ($room !== null && (Group::query()->whereKey($room)->doesntExist() || SecretRooms::closed($room))) {
                throw new ManagerRefused('group の番号のグループはありません。');
            }
            $changes[] = ProposeChangeTool::change($change) + ($room === null || $room === (int) $read->group_id ? [] : ['room' => $room]);
        }
        if ($pictures !== [] && $changes !== []) {
            throw new ManagerRefused('draw は、ほかの changes といっしょには使えません。');
        }
        if ($changes === [] && $say === '' && $pictures === []) {
            throw new ManagerRefused('say も changes も空です。');
        }
        if ($changes === []) {
            $posted = ($this->post)($read->manager, $read->group, $say === '' ? '描きました。' : $say, images: array_slice($pictures, 0, 3), inReplyTo: $message);
        } else {
            $posted = app(ManagerDesk::class)->propose($read->manager, $read->group, $read->requester, $changes, $message, $say);
        }
        if ($svg !== null) {
            Cache::put(self::DRAWING.$posted->getKey(), $svg, now()->addDays(self::DRAWING_DAYS)); // 「もう少し暗く」と言われたら、ここから直す
        }
        $read->update(['status' => ManagerRead::DONE]);
    }

    /** 読めなかった */
    public function fail(int $id): void
    {
        $read = $this->taken($id);
        self::seeing($read, fn () => $this->giveUp($read));
    }

    private function giveUpOld(): void
    {
        $old = now()->subMinutes(self::ANSWER_MINUTES);
        ManagerRead::query()->where(fn ($q) => $q->where('status', ManagerRead::TAKEN)->where('taken_at', '<', $old))
            ->orWhere(fn ($q) => $q->where('status', ManagerRead::WAITING)->where('created_at', '<', now()->subHours(self::KEEP_HOURS)))->get()
            ->each(fn (ManagerRead $read) => self::seeing($read, fn () => $this->giveUp($read)));
    }

    private function giveUp(ManagerRead $read): void
    {
        $read->update(['status' => ManagerRead::FAILED]);
        $message = GroupMessage::query()->find($read->message_id);
        if ($message !== null && $read->group !== null && $read->manager !== null) {
            ($this->post)($read->manager, $read->group, 'すみません、うまく読み取れませんでした。何も変えていません。もう一度、短く分けて頼んでみてください。', inReplyTo: $message);
        }
    }

    /** @throws ManagerRefused */
    private function taken(int $id): ManagerRead
    {
        return ManagerRead::query()->where('status', ManagerRead::TAKEN)->find($id) ?? throw new ManagerRefused('その頼みは、もう終わっています。');
    }

    /** 直す元になる、前に描いた図。返信先のもの、無ければこの会話で最後に描いたもの @return array{message: int, svg: string}|null */
    private function drawing(GroupMessage $message): ?array
    {
        $ids = $message->in_reply_to_id !== null ? [(int) $message->in_reply_to_id] : [];
        array_push($ids, ...GroupMessage::query()->where('group_id', $message->group_id)->where('id', '<', $message->getKey())->orderByDesc('id')->limit(20)->pluck('id')->map(fn ($id): int => (int) $id));
        foreach ($ids as $id) {
            if (is_string($svg = Cache::get(self::DRAWING.$id))) {
                return ['message' => $id, 'svg' => $svg];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function line(GroupMessage $m): array
    {
        return ['id' => (int) $m->getKey(), 'by' => ['id' => $m->member_id, 'name' => $m->author?->name], 'body' => mb_substr((string) $m->body, 0, 2000)]
            + (($images = PictureReader::images($m)) === [] ? [] : ['images' => $images]);
    }

    /**
     * changes に使える、ほかの形の説明（係の側を入れ替えなくても増やせるように、ここで渡す）
     *
     * @return list<string>
     */
    private static function more(bool $inRoom, bool $ownerOnly): array
    {
        return [
            '察しのよい管理人でいる: 言葉どおりでなく、何をしてほしいのかを会話の流れ（before）と groups・group.members から考える。ぼんやりした頼み（「なんか寂しい」「もっと楽しく」）にも、合いそうな形を 1 つ決めて changes で見せる。'
            .'見せるだけでは何も変わらず、違えば「やめておく」を押せるので、迷ったら聞き返すより案を出す。聞き返すのは、どれを指すか本当に分からないときだけ、選べるように候補を挙げて 1 つだけ',
            '話しかけられただけ、相談、感想、質問なら、変更にせずふつうに話す。できないことは、できないと正直に言い、近いことができれば勧める。何ができるかを聞かれたら can から、その人に合いそうなものを 3 つほど。'
            .'「はい」「それで」のような返事には、前に見せたものの「やる」のボタンを押してもらうよう伝える（あなたは押せない）。say は会話の言葉で 1〜3 文。はじめに短く相槌を打ってから本題に入る（「了解です！」「いいですね、」など。毎回同じにしない）',
            '速く答える: groups と group.members にあることは読み直さない。look は、足りないことを 1 度にまとめて読む',
            ...($inRoom ? ['いまのグループは、管理人に頼むためだけの部屋（管理人室）。グループへの変更には必ず、頼みが指すグループの番号を付ける。名前は言いまちがいや略し方でもよく、直前に話していたグループのこともある。'
                .'「ここ」と言われたら、この部屋のことではなく、直前の話のグループのことと考える。管理人室そのものは変えられない',
                '書き込みへのリンク（/flow/グループの番号?m=書き込みの番号）が貼られていたら、その書き込みのこと'] : []),
            ...($ownerOnly ? ['いまの部屋には、オーナーとあなたしかいない。ほかのメンバーには部屋があることも見えないので、みんなに言えない相談も受けてよい。'
                .'隠した部屋（入っていない人には名前も中身も見えないグループ）を頼まれたら {"kind":"create","value":"部屋の名前","secret":true}'] : [
                    '隠した部屋（入っていない人には名前も見えないグループ）は、ここでは作れない。頼まれたら、オーナーと管理人だけの「管理人室」（🗝️）で書いてもらうよう話す',
                ]),
            '決まった形（name・description・icon・category・event）を、いまのグループではないグループに使うときは、"group":グループの番号 を足す',
            '人や AI（管理人自身も）のニックネームは do に {"type":"rename","id":5,"name":"新しい名前"}。undo は null でよい',
            ...(PictureChanges::enabled() ? [
                '画像を変える頼みは {"kind":"image","place":"group","id":12,"image":345}。place は group（グループのアイコン）・cover（グループの上の写真）・avatar（メンバーや AI の写真。管理人自身は manager の id）・'
                .'member_cover（メンバーのページの上の写真）・logo（SNS のロゴ）・favicon・login（ログインページの画像）・background（SNS 全体の背景）。id は group・cover・avatar・member_cover のグループかメンバーの番号。'
                .'image は書き込みの images にある番号で、request、replied_to、頼んだ人の少し前の書き込みの順に探す。外すときは image を null。画像の中身は見られない。'
                .'画像が貼られていなければ、say に「'.PictureReader::WHICH.'」とそのまま書く',
                '新しい絵を頼まれたら、あなたが図（SVG）で描く。場所が決まっていれば {"kind":"image","place":"group","id":12,"svg":"<svg …>"}（image の代わりに svg）、絵だけなら {"kind":"draw","svg":"<svg …>"} だけを出す。'
                .'何を描くか頼まれていれば、聞き返さずに描いて見せる。直してと言われたら、drawing.svg（前に描いた図）を直して、全体を出し直す',
                '図の決まり: <svg viewBox="0 0 400 400" xmlns="http://www.w3.org/2000/svg">。group・avatar・logo・favicon は正方形、cover・member_cover・login・background は 1200×675 くらいの横長。'
                .'使えるのは g・use・path・rect・circle・ellipse・line・polygon・polyline と、defs の linearGradient・radialGradient、transform、opacity だけ。'
                .'text・filter・clip-path・mask・image・CSS のクラスは使えない（出し直しになる）。色は #rrggbb。40KB まで、形は 300 個まで',
                '図の描き方: いちばん下に地の色を端まで敷く。丸や小さく切られても分かるように、主役を 1 つ、真ん中に大きく。光の向きを決め、グラデーションと影と明るい縁で立体に見せる。色は 5 色くらいにまとめ、いまの見た目（look）に合わせる。細い線や細かい字は入れない',
            ] : []),
            ...(AppChanges::enabled() ? [
                'アプリを入れる案を出すときは、say に、それが何をするものかを初めての人に分かる言葉で 1〜2 文紹介する。名前だけを出さない',
                'アプリの出し入れは {"kind":"app","app":"map","on":false}。app は flow・stock（前の名前は Wiki。Wiki と言われたら stock のこと）・map・form（アンケート）・ticket。外しても中身は消えない。日記・タイムラインなど SNS の機能は setting の feature_… を使う',
            ] : []),
        ];
    }

    /** @return array<string, string> */
    private static function settings(): array
    {
        $settings = [];
        foreach (SnsSettingKey::cases() as $key) {
            $settings[$key->value] = $key->label();
        }

        return $settings;
    }
}
