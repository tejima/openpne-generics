<?php

namespace App\Features\Priv8Manager;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\AiAccount\Exceptions\AiAccountActionException;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Member\Actions\SetAvatar;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8Flow\TalkChoice;
use App\Features\Priv8Flow\TalkChoices;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Look\LookWords;
use App\Features\Priv8Manager\Power\ManagerPower;
use App\Features\Priv8Manager\Power\PowerLook;
use App\Features\Priv8Manager\Power\PowerReader;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Features\Priv8Manager\Site\AppChanges;
use App\Features\Priv8Manager\Site\PictureChanges;
use App\Features\Priv8Manager\Site\PictureReader;
use App\Features\Priv8Manager\Welcome\WelcomeTour;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * priv8: 管理人へのお願い（manager-ask、2026-12-25）。
 * Flow で「管理人さん、ここの名前を「…」にして」と書くと、管理人が
 *
 *   1. 何をどう変えるかを会話に出し（まだ変えない）
 *   2. その変更を画面でも自分でできる人が「やる」を押したら変え
 *   3. 「元に戻す」で前の値に戻す（あとからほかの人が変えたものには触らない）
 *
 * できるのは ManagerChanges にあることだけ。消す・人を外すは断る（何でもできる形 = Power\ManagerPower のときは、どれもする）。頼んだ人が自分では変えられないなら、変えられる人の OK を待つ。
 * 書き込みが確定したあとに動くので（GroupMessagePosted）、ここで失敗しても書き込みは残る。
 */
class ManagerDesk
{
    /** これから置く管理人の名前（2026-12-27） */
    public const NAME = 'AI管理人';

    /** 管理人とみなす名前。前からいる管理人の名前は変えない */
    public const NAMES = [self::NAME, 'コミュニティ管理人'];

    /** ニックネームを変えたときに、どのメンバーが管理人かを覚えておく印（SiteValues。id・name） */
    public const RENAMED = 'manager';

    private const AVATAR = 'priv8/manager/avatar.jpg';

    private const YES = 'やる';

    /** 見た目の試着のとき */
    private const WEAR = 'これにする';

    private const NO = 'やめておく';

    private const UNDO = '元に戻す';

    private const HELP = "お呼びですか。こんなふうに頼んでください。\n\n"
        ."・ここの名前を「冬の合宿」にして\n・アイコンを⛺にして\n・説明を「持ち物と集合の相談」にして\n"
        ."・土曜の20時に飲み会を入れて\n・ここを「イベント」のカテゴリーに入れて\n・「写真部」というグループを作って\n\n"
        .'変える前に必ず見せます。変えたあとも、元に戻せます。';

    public const ROOM_HELP = "ここは、管理人への頼みごとの場所です。ふだんの言葉で書いてください。AI が読んで考え、返事します。\n\n"
        ."・ごはんグループの名前を「夜ごはん」にして\n・ごはんグループのアイコンを🍜にして\n・ごはんグループに、土曜の20時に飲み会を入れて\n・「写真部」というグループを作って\n\n"
        ."見た目・画像・アプリ・メンバーのことも頼めます。「何ができる？」と書くと、全部見せます。\n\n"
        .'変える前に必ず見せます。変えたあとも、元に戻せます。';

    /** 何でもできる形を使わないサイトの管理人室 */
    private const PLAIN_ROOM_HELP = "ここは、管理人への頼みごとの場所です。こんなふうに書いてください。\n\n"
        ."・ごはんグループの名前を「夜ごはん」にして\n・ごはんグループのアイコンを🍜にして\n・ごはんグループの説明を「みんなの夕食の相談」にして\n"
        ."・ごはんグループに、土曜の20時に飲み会を入れて\n・「写真部」というグループを作って\n\n"
        .'変えられるのは、画面で自分でも変えられる人だけです。変える前に必ず見せます。変えたあとも、元に戻せます。';

    private const LOOK_HELP = "\n\n見た目も変えられます。まず、あなただけに見せます。\n\n・夜の酒場っぽくして\n・背景を青にして\n・もう少し暗くして\n・もとの見た目に戻して";

    private const PICTURE_HELP = "\n\n画像も変えられます。画像を貼って、いっしょに書いてください。\n\n・ごはんグループのアイコンをこの画像にして\n・ファビコンをこれにして\n・ログインページの画像をこれにして\n・〇〇さんの写真をこれにして\n・あなたの写真をこれにして";

    private const DRAW_HELP = "\n\n画像が無くても、私が絵を描きます。\n\n・ごはんグループのアイコンを、湯気の立つ鍋の絵にして\n・冬の山小屋の絵を描いて";

    private const APP_HELP = "\n\nアプリの出し入れもできます。外しても、中身は消えません。\n\n・Map を外して\n・Stock を入れて";

    private const POWER_HELP = "\n\nSNS のことなら、ほかにも何でも頼めます。\n\n"
        ."・（消したい書き込みのリンクを貼って）これを消して\n・日記「題」を消して\n・〇〇さんをごはんグループから外して\n・〇〇さんのニックネームを「△△」にして\n・〇〇さんがログインできないようにして\n"
        ."・〇〇さんに「あした10時に集合です」とメッセージを送って\n・日記「題」に「本文」と書いて\n・タイムラインの機能を止めて\n"
        .'・「合宿」を探して'."\n・〇〇さんの日記を見せて\n\n元に戻せないことは、押す前にそう書きます。";

    public function __construct(
        private readonly ManagerChanges $changes,
        private readonly GroupOperator $groups,
        private readonly CreateGroupMessage $post,
        private readonly CreateAiAccount $createAi,
        private readonly SetAvatar $setAvatar,
        private readonly ManagerReader $reader,
        private readonly PictureReader $pictures,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_ask') && (bool) config('priv8.ai_manager');
    }

    public static function help(): string
    {
        $help = match (true) {
            ! ManagerRoom::enabled() => self::HELP,
            (bool) config('priv8.manager_power') => self::ROOM_HELP,
            default => self::PLAIN_ROOM_HELP,
        };

        return $help.(Look::enabled() ? self::LOOK_HELP : '').(PictureChanges::enabled() ? self::PICTURE_HELP.(ManagerReader::alive() ? self::DRAW_HELP : '') : '').(AppChanges::enabled() ? self::APP_HELP : '').(ManagerPower::on() ? self::POWER_HELP : '');
    }

    public function handle(GroupMessagePosted $event): void
    {
        $message = $event->message;
        $group = $message->group;
        if (! self::enabled() || $event->author->isAiAccount() || ! $group instanceof Group || PrivateChannels::isPrivate((int) $group->getKey())) {
            return;
        }
        try {
            $ask = $message->in_reply_to_id === null ? null : ManagerAsk::query()
                ->where(fn ($q) => $q->where('proposal_message_id', $message->in_reply_to_id)->orWhere('result_message_id', $message->in_reply_to_id))->first();
            $answered = TalkChoice::query()->where('answer_message_id', $message->getKey())->exists();
            if (app(WelcomeTour::class)->takes($group, $message, $event->author, $answered)) {
                return; // 最初の案内（manager-welcome）の質問への答え
            }
            if ($ask !== null && $answered) {
                $this->answered($ask, $message, $event->author);
                app(WelcomeTour::class)->decided($group, $ask);

                return;
            }
            $text = AskReader::calling((string) $message->body);
            if (ManagerRoom::enabled() && ! ManagerRoom::takes($group)) {
                if ($text !== null && ! $answered) {
                    $this->lead($group, $message, $event->author);
                }

                return;
            }
            if (ManagerRoom::takes($group)) {
                if (! $answered && ($text !== null || $this->forManager($message))) {
                    $this->think($group, $message, $event->author);
                }

                return;
            }
            if ($text === null && ! $answered && $message->in_reply_to_id !== null && PictureChanges::enabled() && $this->toManager($message)) {
                $text = $this->pictureGiven($message); // 「どの画像にしますか」に、画像で答えた
            }
            if ($text === null && ! $answered && $message->in_reply_to_id !== null && ManagerReader::alive() && $this->toManager($message)) {
                $text = Str::trim((string) $message->body); // 管理人の言葉への返信は、呼びかけが無くても管理人あて
            }
            if ($text === null && ! $answered && $message->in_reply_to_id !== null && Look::enabled() && $this->toManager($message)
                && LookWords::read((string) $message->body, Look::PLAIN) !== null) {
                $text = Str::trim((string) $message->body); // 試着を見て「もう少し暗くして」と返した
            }
            if ($ask !== null && ! $answered && $text === null) {
                return; // 「こう変えます」への、ただの返事
            }
            if ($text !== null) {
                $this->asked($group, $message, $event->author, $text);
            }
        } catch (Throwable $e) {
            // 頼みの処理が落ちても、書き込みは成功している
            report($e);
        }
    }

    /** 決まった言い方だけで足りる、短い 1 つの頼みか（「」の中は数えない）。長いもの・つながったものは、読み落とさないように Claude に回す */
    private static function simple(string $text): bool
    {
        $plain = (string) preg_replace('/[「『"“][^」』"”]*[」』"”]/u', '「」', $text);

        return mb_strlen($plain) <= 30 && preg_match('/[、。\n].+/u', $plain) !== 1;
    }

    /** 画像を待っている返事に画像が来たら、もとの頼みの言葉。そうでなければ null */
    private function pictureGiven(GroupMessage $message): ?string
    {
        $question = GroupMessage::query()->find($message->in_reply_to_id);
        $asked = $question === null || ! str_contains((string) $question->body, PictureReader::WHICH) ? null : GroupMessage::query()->find($question->in_reply_to_id);
        if ($asked === null || (int) $asked->member_id !== (int) $message->member_id || PictureReader::images($message) === []) {
            return null;
        }

        return AskReader::calling((string) $asked->body) ?? Str::trim((string) $asked->body);
    }

    /** ほかのチャンネルで呼ばれたら、何も変えずに管理人室へ案内する */
    private function lead(Group $group, GroupMessage $message, Member $author): void
    {
        [$room, $manager] = [app(ManagerRoom::class)->ensure($author), $this->manager()];
        if ($room === null || $manager === null) {
            return;
        }
        $this->enter($group, $manager, $author, $message);
        $this->say($manager, $group, "頼みごとは「{$room->name}」で受けています。ここでは何も変えていません。\n".route('priv8.flow.show', $room), $message);
    }

    /** 管理人室の書き込みが、管理人あてか（ほかの人への返信と、ほかの人を呼んだものは、ただの話） */
    private function forManager(GroupMessage $message): bool
    {
        return $message->in_reply_to_id === null ? preg_match('/^\s*[@＠]/u', (string) $message->body) !== 1 : $this->toManager($message);
    }

    /**
     * 管理人室で書かれたことは、決まった言い方では答えず、毎回 AI（サーバーの外の Claude）が読んで決める（2026-12-25）。
     * AI が動いていなければ、そう言う。頼みは取っておき、動きだしたら読む。
     * 何でもできる形がオフのサイトでは、AI に読ませない（読んだものを、頼んだ人の権限で確かめられないため）
     */
    private function think(Group $group, GroupMessage $message, Member $author): void
    {
        $manager = $this->manager();
        if ($manager === null) {
            return;
        }
        if (! config('priv8.manager_power')) {
            if (LocalReader::alive()) {
                // この SNS を入れた AI が、同じ PC で読む（manager-local）
                $this->enter($group, $manager, $author, $message);
                $this->reader->ask($group, $message, $author, $manager);

                return;
            }
            // 何でもできる形を使わないサイト: 決まった言い方の頼みだけを、画面と同じ権限で受ける
            $this->asked($group, $message, $author, AskReader::calling((string) $message->body) ?? Str::trim((string) $message->body));

            return;
        }
        $this->enter($group, $manager, $author, $message);
        if (! ManagerPower::on()) {
            $this->say($manager, $group, 'いまは、管理人の AI を止めてあります（新しい人が登録したため、など）。何も変えていません。動かすかどうかは、SNS の管理者が決めてください。', $message);

            return;
        }
        $awake = ManagerReader::alive();
        $this->reader->ask($group, $message, $author, $manager);
        if (! $awake) {
            $this->say($manager, $group, 'いまは考える AI が動いていないので、まだ読めていません。何も変えていません。動きだしたら読んで、ここに返事します。', $message);
        }
    }

    private function enter(Group $group, Member $manager, Member $author, GroupMessage $message): void
    {
        if (! GroupTalkAccess::canPost($group, $manager)) {
            // 呼ばれたチャンネルに入る（ただのメンバーとして）
            $this->groups->add(new OperationContext($author, 'ai-manager', 'talk:'.$message->getKey()), $group, $manager);
        }
    }

    private function toManager(GroupMessage $message): bool
    {
        $manager = $this->manager();

        return $manager !== null && GroupMessage::query()->whereKey($message->in_reply_to_id)->where('member_id', $manager->getKey())->exists();
    }

    private function asked(Group $group, GroupMessage $message, Member $author, string $text): void
    {
        $manager = $this->manager();
        if ($manager === null) {
            return;
        }
        $this->enter($group, $manager, $author, $message);
        $about = $message->in_reply_to_id === null ? null : GroupMessage::query()->find($message->in_reply_to_id);
        if ($text === '') {
            $this->say($manager, $group, self::help(), $message);

            return;
        }
        if (PictureChanges::enabled() && PictureReader::drawing($text, $message)) {
            ManagerReader::alive() ? $this->reader->ask($group, $message, $author, $manager)
                : $this->say($manager, $group, 'すみません、いまは絵を描けません（絵を考える係が動いていません）。画像を貼ってもらえれば、それに変えます。何も変えていません。', $message);

            return;
        }
        if (! ManagerReader::alive() || self::simple($text)) {
            try {
                $site = (PictureChanges::enabled() ? $this->pictures->read($text, $group, $author, $manager, $message) : null) ?? (AppChanges::enabled() ? AppChanges::read($text) : null);
                if ($site !== null) {
                    $this->propose($manager, $group, $author, [$site], $message);

                    return;
                }
            } catch (ManagerRefused $e) {
                $this->say($manager, $group, $e->getMessage().' 何も変えていません。', $message);

                return;
            }
        }
        $look = Look::enabled() ? LookWords::read($text, (Look::trial($author) ?? ['spec' => Look::currentSpec()])['spec']) : null;
        if ($look !== null) {
            $this->propose($manager, $group, $author, [$look], $message);

            return;
        }
        if (ManagerReader::alive() && ! self::simple($text)) {
            $this->reader->ask($group, $message, $author, $manager);

            return;
        }
        $powers = [];
        if (ManagerPower::on()) {
            try {
                $powers = PowerReader::read($text, $group, $author, $about);
                $answer = $powers === [] ? PowerLook::answer($text) : null;
            } catch (ManagerRefused $e) {
                if (ManagerReader::alive()) {
                    $this->reader->ask($group, $message, $author, $manager);

                    return;
                }
                $this->say($manager, $group, $e->getMessage().' 何も変えていません。', $message);

                return;
            }
            if ($answer !== null) {
                $this->say($manager, $group, $answer, $message);

                return;
            }
        } elseif (AskReader::irreversible($text)) {
            $this->say($manager, $group, '消すことと、人を外すことは、元に戻せないので私はしません。管理者の方が、画面から行ってください。', $message);

            return;
        }
        $changes = $powers === [] ? AskReader::read($text, CarbonImmutable::now()) : $powers;
        $room = $powers === [] && (ManagerPower::on() || ManagerRoom::takes($group)) ? PowerReader::room($text) : null;
        if ($room !== null && ! $room->is($group)) {
            // 「写真グループの名前を…」のように、ほかのグループのこと
            $changes = array_map(fn (array $c): array => $c['kind'] === 'create' ? $c : $c + ['room' => (int) $room->getKey()], $changes);
        }
        if ($changes === [] && ManagerReader::alive()) {
            $this->reader->ask($group, $message, $author, $manager);

            return;
        }
        if ($changes === []) {
            $this->say($manager, $group, preg_match('/ありがと/u', $text) === 1 ? 'どういたしまして。' : "すみません、まだ読み取れませんでした。何も変えていません。\n\n".self::help(), $message);

            return;
        }
        try {
            $this->propose($manager, $group, $author, $changes, $message);
        } catch (ManagerRefused $e) {
            $this->say($manager, $group, $e->getMessage().' 何も変えていません。', $message);
        }
    }

    /**
     * 何をどう変えるかを見せて、OK を待つ（MCP の propose-change も、ここを通る）。
     *
     * @param  list<array<string, mixed>>  $changes
     *
     * @throws ManagerRefused
     */
    public function propose(Member $manager, Group $group, Member $requester, array $changes, ?GroupMessage $request, string $note = ''): GroupMessage
    {
        if (ManagerRoom::aimless($group, $changes)) {
            throw new ManagerRefused(ManagerRoom::WHICH);
        }
        foreach ($changes as $change) {
            if (($problem = ManagerChanges::problem($group, $change)) !== null) {
                throw new ManagerRefused($problem);
            }
        }
        $deciders = $this->deciders($group, $changes, (int) $requester->getKey());
        if ($deciders === []) {
            throw new ManagerRefused('これを決められる人が、このチャンネルにいません。');
        }
        $look = $changes !== [] && array_filter($changes, fn (array $c): bool => $c['kind'] !== 'look') === [];
        $own = in_array((int) $requester->getKey(), array_column($deciders, 'id'), true);
        $lines = implode("\n", array_map(fn (array $c): string => ManagerChanges::line($group, $c), $changes));
        ['images' => $images, 'note' => $which] = app(PictureChanges::class)->preview($changes);
        $body = ($note === '' ? '' : $note."\n\n").($look ? 'こんな見た目はどうでしょう。' : 'こう変えます。')."\n\n{$lines}\n\n".($which === '' ? '' : $which."\n\n");
        if (in_array('look', array_column($changes, 'kind'), true) && $own) {
            $body .= "いま、あなたの画面だけ試着しています。ほかの人には、まだ見えていません。\n\n";
        }
        $mentions = [];
        $undoable = array_filter($changes, ManagerChanges::undoable(...));
        $after = count($undoable) === count($changes) ? 'あとから元に戻せます。' : ($undoable === [] ? '押すと、元に戻せません。' : '⚠️ のものは、押すと元に戻せません。');
        if ($own) {
            $body .= 'よければ「'.($look ? self::WEAR : self::YES)."」を押してください。{$after}";
        } else {
            foreach (array_slice($deciders, 0, 3) as $decider) {
                $mentions[] = ['member_id' => $decider['id'], 'offset' => mb_strlen($body), 'length' => mb_strlen('@'.$decider['name'])];
                $body .= '@'.$decider['name'].' ';
            }
            $body .= "決められる方の OK を待っています。{$after}";
        }

        $proposal = $this->ask($manager, $group, $body, [$look ? self::WEAR : self::YES, self::NO], array_column($deciders, 'id'), $request, $mentions, $images);
        ManagerAsk::query()->create([
            'group_id' => $group->getKey(), 'manager_id' => $manager->getKey(), 'requester_id' => $requester->getKey(),
            'request_message_id' => $request?->getKey(), 'proposal_message_id' => $proposal->getKey(),
            'status' => ManagerAsk::PROPOSED, 'changes' => $changes,
        ]);

        return $proposal;
    }

    /**
     * 選んでもらったものを、その場で変えて「元に戻す」を付ける（最初の案内。何が変わるかは、押したボタンに書いてある）
     *
     * @param  list<array<string, mixed>>  $changes
     * @return list<array<string, mixed>>
     *
     * @throws ManagerRefused
     */
    public function carryOut(Member $manager, Group $group, Member $requester, array $changes, GroupMessage $request, string $say): array
    {
        if (! ManagerChanges::mayDecide($requester, $group, $changes, (int) $requester->getKey())) {
            throw new ManagerRefused('いまは、これを決められないようです。');
        }
        $context = new OperationContext($requester, 'ai-manager', 'talk:'.$request->getKey(), $requester);
        $done = DB::transaction(fn (): array => array_map(fn (array $c): array => $this->changes->apply($group, $c, $context, $manager), $changes));
        $manager->refresh(); // 管理人の名前を変えたとき
        $link = implode('', array_map(fn (array $c): string => $c['kind'] === 'create' ? "\n".route('priv8.flow.show', $c['id']) : '', $done));
        $result = $this->ask($manager, $group, $say.$link, [self::UNDO], [(int) $requester->getKey()], $request);
        ManagerAsk::query()->create([
            'group_id' => $group->getKey(), 'manager_id' => $manager->getKey(), 'requester_id' => $requester->getKey(),
            'request_message_id' => $request->getKey(), 'result_message_id' => $result->getKey(),
            'status' => ManagerAsk::APPLIED, 'decided_by' => $requester->getKey(), 'changes' => $done,
        ]);

        return $done;
    }

    /** ボタンの答え（答えの返信が投稿されたとき）。ボタンを押さずに書いた返信では動かない */
    private function answered(ManagerAsk $ask, GroupMessage $reply, Member $by): void
    {
        $choice = TalkChoice::query()->where('answer_message_id', $reply->getKey())->first();
        [$group, $manager, $requester] = [$ask->group, $ask->manager, $ask->requester];
        if ($choice === null || $group === null || $manager === null || $requester === null) {
            return;
        }
        $context = new OperationContext($requester, 'ai-manager', 'talk:'.$reply->getKey(), $by);
        // 押したときにも決められる人かを確かめる（見せたあとに管理者でなくなっていることがある）
        $may = ManagerChanges::mayDecide($by, $group, $ask->changes, (int) $requester->getKey());

        if ((int) $ask->proposal_message_id === (int) $reply->in_reply_to_id) {
            if ($ask->status !== ManagerAsk::PROPOSED) {
                return;
            }
            if ((int) $choice->answer_index !== 0) {
                $ask->update(['status' => ManagerAsk::DECLINED, 'decided_by' => $by->getKey()]);
                Look::dropPhotos($ask->changes);
                PictureChanges::dropDrawings($ask->changes);
                $this->say($manager, $group, in_array('look', array_column($ask->changes, 'kind'), true) ? 'わかりました。試着をやめました。ほかの人の画面は、変わっていません。' : 'わかりました。何も変えていません。', $reply);

                return;
            }
            try {
                if (! $may) {
                    throw new ManagerRefused('いまは、これを決められないようです。');
                }
                $done = DB::transaction(fn (): array => array_map(fn (array $c): array => $this->changes->apply($group, $c, $context, $manager), $ask->changes));
            } catch (ManagerRefused $e) {
                $ask->update(['status' => ManagerAsk::FAILED, 'decided_by' => $by->getKey()]);
                $this->say($manager, $group, $e->getMessage().' 何も変えていません。', $reply);

                return;
            }
            $ask->update(['status' => ManagerAsk::APPLIED, 'decided_by' => $by->getKey(), 'changes' => $done]);
            PictureChanges::dropDrawings($done);
            if (! Group::query()->whereKey($group->getKey())->exists()) {
                return; // このグループごと消した。お願いの記録も一緒に消えている
            }
            if (array_filter($done, ManagerChanges::undoable(...)) === []) {
                $this->say($manager, $group, 'やりました。', $reply);

                return;
            }
            $links = implode('', array_map(fn (array $c): string => $c['kind'] === 'create' ? "\n".route('priv8.flow.show', $c['id']) : '', $done));
            $deciders = array_column($this->deciders($group, $done, (int) $requester->getKey()), 'id');
            $result = $this->ask($manager, $group, "了解です、変えました。違ったら、いつでも戻せます。{$links}", [self::UNDO], $deciders, $reply);
            $ask->update(['result_message_id' => $result->getKey()]);

            return;
        }

        if ($ask->status !== ManagerAsk::APPLIED || ! $may) {
            return;
        }
        $left = DB::transaction(fn (): array => array_values(array_filter(array_map(
            fn (array $c): ?string => $this->changes->undo($group, $c, $context), array_reverse($ask->changes)))));
        $ask->update(['status' => ManagerAsk::UNDONE]);
        $this->say($manager, $group, count($left) === count($ask->changes) ? implode("\n", $left) : Str::trim("元に戻しました。\n".implode("\n", $left)), $reply);
    }

    /**
     * このチャンネルにいて、決められる人（頼んだ人を先に）
     *
     * @return list<array{id: int, name: string}>
     */
    private function deciders(Group $group, array $changes, int $requesterId): array
    {
        return Member::query()->whereIn('id', $group->members()->select('member_id'))->whereNull('owner_member_id')->where('is_login_rejected', false)
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$requesterId])->orderBy('id')->get()
            ->filter(fn (Member $m): bool => ManagerChanges::mayDecide($m, $group, $changes, $requesterId))
            ->map(fn (Member $m): array => ['id' => (int) $m->getKey(), 'name' => (string) $m->name])->values()->all();
    }

    /**
     * @param  list<string>  $options
     * @param  list<int>  $allowed
     * @param  list<array{member_id: int, offset: int, length: int}>  $mentions
     * @param  list<UploadedFile>  $images
     */
    private function ask(Member $manager, Group $group, string $body, array $options, array $allowed, ?GroupMessage $to, array $mentions = [], array $images = []): GroupMessage
    {
        ['body' => $body, 'suffix' => $suffix] = TalkChoices::compose($body, $options);

        return TalkChoices::whilePosting((int) $manager->getKey(), (int) $group->getKey(), $options, $allowed, $suffix,
            fn (): GroupMessage => ($this->post)($manager, $group, $body, $mentions, $images, inReplyTo: $to));
    }

    private function say(Member $manager, Group $group, string $body, GroupMessage $to): void
    {
        ($this->post)($manager, $group, $body, inReplyTo: $to);
    }

    /** このサイトの管理人（SNS の管理者が持つ AI アカウント）。いなければ迎える */
    public function manager(): ?Member
    {
        $admins = Member::query()->whereNull('owner_member_id')->where('is_login_rejected', false)->orderBy('id')->get()->filter(fn (Member $m): bool => SiteAdmin::is($m));
        $named = app(SiteValues::class)->get(self::RENAMED)['id'] ?? null;
        $manager = $named === null ? null : Member::query()->whereIn('owner_member_id', $admins->modelKeys())->find($named); // ニックネームを変えた管理人
        $manager ??= Member::query()->whereIn('name', self::NAMES)->whereIn('owner_member_id', $admins->modelKeys())->orderBy('id')->first();
        foreach ($manager === null ? $admins : [] as $owner) {
            try {
                $manager = ($this->createAi)($owner, self::NAME);
                break;
            } catch (AiAccountActionException $e) {
                report($e); // AI アカウントの数がいっぱい・提供していない
            }
        }
        if ($manager === null) {
            // 新しく作れないサイトでは、呼んでも黙ったままにしない。SNS の管理者の AI のうち、いちばん古いものが代わりに答える
            $other = Member::query()->whereIn('owner_member_id', $admins->modelKeys())->where('is_login_rejected', false)->orderBy('id')->first();
            if ($other !== null || $admins->isEmpty()) {
                return $other;
            }
            // AI が 1 人もいないサイト（「メンバーに AI アカウントを作らせる」がオフなど）でも、管理人はサイトの係なので置く
            $manager = (new Member)->forceFill(['name' => self::NAME, 'owner_member_id' => $admins->first()->getKey()]);
            $manager->save();
        }
        if ($manager->avatar()->doesntExist() && is_file(public_path(self::AVATAR))) {
            ($this->setAvatar)($manager, new UploadedFile(public_path(self::AVATAR), 'manager.jpg', 'image/jpeg', null, true));
        }

        return $manager;
    }
}
