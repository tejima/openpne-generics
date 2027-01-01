<?php

namespace Tests\Feature\Priv8;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 管理人の返事を考えさせる依頼文（openpne-local の responder.php）。2026-12-27 の点検で見つけた、事実と違う返事を防ぐ決まり */
class ManagerResponderTest extends TestCase
{
    private function responder(string $mode, string $input): ProcessResult
    {
        return Process::input($input)->run([PHP_BINARY, base_path('.agents/skills/openpne-local/scripts/responder.php'), $mode]);
    }

    /** @param list<array{member_id: int, by: string, body: string}> $before */
    private function context(array $before = []): array
    {
        return ['owner_id' => 1, 'ai_id' => 2, 'member_id' => 1, 'member_name' => 'オーナー', 'kind' => 'room', 'ai_name' => '管理人',
            'body' => '幹部だけの秘密の部屋がほしい', 'before' => $before, 'guide' => 'http://localhost/diary/new', 'url' => 'http://localhost'];
    }

    public function test_the_manager_is_told_what_it_cannot_do_before_and_after_the_operation(): void
    {
        $first = $this->responder('prompt', (string) json_encode($this->context()))->output();
        $second = $this->responder('followup', (string) json_encode(['context' => $this->context(), 'answer' => '', 'done' => '- 作った', 'failed' => '']))->output();

        foreach ([$first, $second] as $prompt) {
            $this->assertStringContainsString('グループは隠せない', $prompt);
            $this->assertStringContainsString('色の番号', $prompt);
        }
        $this->assertStringContainsString('Cloudflare のトンネル', $first);
        $this->assertStringNotContainsString('Cloudflare のトンネル', $second);
    }

    public function test_marks_that_would_show_as_they_are_are_taken_off_the_reply(): void
    {
        $answer = (string) json_encode(['reply' => '**設定**で `English` を選びます']);

        $this->assertSame('設定で English を選びます', $this->responder('final', (string) json_encode(['answer' => $answer]))->output());
    }

    public function test_a_reply_does_not_say_done_when_nothing_was_done(): void
    {
        $answer = fn (string $reply, array $groups = []): string => (string) json_encode(['reply' => $reply, 'settings' => [], 'groups' => $groups]);
        $readable = fn (string $a): bool => $this->responder('readable', $a)->successful();

        $this->assertFalse($readable($answer('ページを作っておきました。')));
        $this->assertTrue($readable($answer('ページを作っておきました。', [['op' => 'make', 'kind' => 'stock']])));
        $this->assertTrue($readable($answer('ページを作りましょうか？')));

        // もう一度考えさせても同じなら、できていないと書き足して出す
        $actions = $this->responder('actions', (string) json_encode(['context' => $this->context(), 'answer' => $answer('ページを作っておきました。')]))->output();
        $said = implode('', array_map(fn (string $x): string => (string) base64_decode($x), preg_split('/\s+/', $actions) ?: []));
        $this->assertStringContainsString('まだ何もできていません', $said);
    }

    public function test_what_was_made_can_be_opened_from_the_reply_and_no_diary_is_pushed_in_between(): void
    {
        $final = fn (string $reply): string => $this->responder('final', (string) json_encode(['answer' => json_encode(['reply' => $reply]), 'done' => '- アンケート「出欠」を作りました。（全員に見えます） http://localhost/forms/3']))->output();
        $this->assertSame("作っておきました。\n\n開く: http://localhost/forms/3", $final('作っておきました。'));
        $this->assertSame('ここです http://localhost/forms/3', $final('ここです http://localhost/forms/3'));
        $this->assertStringNotContainsString('/diary/new', $this->responder('followup', (string) json_encode(['context' => $this->context(), 'answer' => '', 'done' => '- 作った', 'failed' => '']))->output());
    }

    /** 2027-01-01: 「社内 SNS にしたい」と話しただけで、名前と色と部屋が一度に決まった。困りごとには、一つだけ提案して返事を待つ */
    public function test_a_wish_gets_one_proposal_and_a_request_is_done(): void
    {
        $did = fn (string $body, array $a): string => $this->responder('actions', (string) json_encode(['context' => ['body' => $body] + $this->context(), 'answer' => json_encode($a)]))->output();
        $said = fn (string $out): string => (string) base64_decode((string) preg_replace('/.*^reply\t(\S*).*/ms', '$1', $out));
        $room = ['reply' => 'それはもったいないですね。「社員のひろば」を作っておきました。', 'settings' => ['brand_color' => '#123456'], 'groups' => [['op' => 'create', 'name' => '社員のひろば']]];

        foreach (['うちは20人くらいのソフトの会社。社内SNSにしたい。営業と開発がぜんぜん話さないんだよね', '営業は営業で、開発は開発で食べに行っちゃう。混ざってほしいんだけど'] as $wish) {
            $out = $did($wish, $room);
            $this->assertStringNotContainsString("group\t", $out);
            $this->assertStringNotContainsString('brand_color', $out);
            $this->assertStringContainsString('それはもったいないですね。', $said($out));
            $this->assertStringContainsString('社員のひろば', $said($out));
            $this->assertStringContainsString('まだ何も変えていません', $said($out));
        }
        foreach (['社員のひろばを作って', 'いいよ', 'みんなで話せる部屋がほしい', '部屋を作りたいです', '緑にしてください'] as $request) {
            $this->assertStringContainsString("group\t", $did($request, $room), $request);
        }
        $this->assertStringContainsString('SNS の名前は、「井戸の会」にしませんか？', $said($did('井戸を掘る会です', ['reply' => '名前は「井戸の会」にしておきました。', 'settings' => ['sns_name' => '井戸の会'], 'groups' => []])));
    }

    /** 2027-01-01: 「毎朝くじを引いて貼っておきます」と 2 度約束したが、管理人が動くのは書き込みがあったときだけ */
    public function test_it_does_not_promise_to_do_something_every_day_by_itself(): void
    {
        $answer = fn (string $reply): string => (string) json_encode(['reply' => $reply, 'settings' => [], 'groups' => []]);
        foreach (['毎朝AIがくじを引いて、組み合わせを貼っておきます。', 'わかりました。毎朝貼るようにしておきますね。', '毎週、自動でお知らせします。'] as $promise) {
            $this->assertFalse($this->responder('readable', $answer($promise))->successful(), $promise);
        }
        foreach (['毎日たくさんの人が来ますね。', '毎朝のくじは、いまの私にはできません。', '毎日の見回りをしましょうか？'] as $fine) {
            $this->assertTrue($this->responder('readable', $answer($fine))->successful(), $fine);
        }
        $actions = $this->responder('actions', (string) json_encode(['context' => ['body' => 'いいね、作って'] + $this->context(), 'answer' => $answer('毎朝貼るようにしておきますね。')]))->output();
        $said = implode('', array_map(fn (string $x): string => (string) base64_decode($x), preg_split('/\s+/', $actions) ?: []));
        $this->assertStringNotContainsString('毎朝貼る', $said);
        $this->assertStringContainsString('新しいアプリがいります', $said);
    }

    /** 2026-12-31: オーナーはアプリを知らないので、紹介して OK をもらってから、一つずつ */
    public function test_an_app_not_in_use_yet_is_introduced_and_asked_about_before_it_is_used(): void
    {
        $context = ['body' => 'だれでも見られるページがほしい', 'settings' => "sns_name\tサイト名\t\"会\"\napp_stock\tStock（アプリ）\tfalse\napp_form\tForm（アプリ）\tfalse"] + $this->context();
        $answer = ['reply' => '', 'settings' => ['sns_name' => '井戸の会', 'app_form' => 'on'], 'groups' => [['op' => 'make', 'kind' => 'stock', 'spec' => ['title' => '寄付の使いみち', 'content' => '本文']]]];
        $did = fn (array $c, array $a): string => $this->responder('actions', (string) json_encode(['context' => $c, 'answer' => json_encode($a)]))->output();
        $said = fn (string $out): string => (string) base64_decode((string) preg_replace('/.*^reply\t(\S*).*/ms', '$1', $out));

        $out = $did($context, $answer);
        $this->assertStringNotContainsString("group\t", $out);
        $this->assertStringNotContainsString('app_form', $out);
        $this->assertStringContainsString("setting\tsns_name", $out);
        $this->assertStringContainsString('だれでも、あとから自由に書き換えられます', $said($out));
        $this->assertStringContainsString('『Stock』を使っていいですか？ よければ、まず「寄付の使いみち」を作ります', $said($out));
        $this->assertStringNotContainsString('Form', $said($out));

        // 聞いたあと・名指しされたとき・もう使っているときは、くり返さない
        $asked = [['member_id' => 2, 'by' => '管理人', 'body' => $said($out)]];
        $only = ['settings' => []] + $answer;
        $this->assertStringContainsString("group\t", $did(['body' => 'いいよ', 'before' => $asked] + $context, $only));
        $this->assertStringContainsString("group\t", $did(['body' => 'Stock に書いて'] + $context, $only));
        $this->assertStringContainsString("group\t", $did(['settings' => "app_stock\tStock（アプリ）\ttrue"] + $context, $only));
        // Stock の OK は、Form の OK ではない
        $form = ['reply' => '', 'settings' => [], 'groups' => [['op' => 'make', 'kind' => 'form', 'spec' => ['title' => '出欠']]]];
        $this->assertStringContainsString('『Form』を使っていいですか', $said($did(['body' => 'いいよ', 'before' => $asked] + $context, $form)));

        $prompt = $this->responder('prompt', (string) json_encode($context))->output();
        $this->assertStringContainsString('Stock「参加者みんなに読んでもらう文書', $prompt);
        $this->assertStringNotContainsString('{APPS}', $prompt);
    }

    /** 座席表は紹介してから始め、AI が書いてきた名前は捨てる */
    public function test_the_seats_are_introduced_first_and_never_take_names_from_the_talk(): void
    {
        $did = fn (array $c): string => $this->responder('actions', (string) json_encode(['context' => $c + $this->context(), 'answer' => json_encode(['reply' => '', 'settings' => [], 'groups' => [['op' => 'make', 'kind' => 'seats', 'group' => 'なにか', 'spec' => ['title' => '3年B組', 'names' => ['田中 実']]]]])]))->output();
        $talked = $did(['body' => '残りの 17 人を探したい']);
        $this->assertStringNotContainsString("group\t", $talked);
        $this->assertStringContainsString('『座席表』を使っていいですか？', base64_decode((string) preg_replace('/^.*reply\t(\S+).*$/s', '$1', $talked)));
        $agreed = $did(['body' => 'いいよ', 'before' => [['member_id' => $this->context()['ai_id'], 'body' => '『座席表』を使っていいですか？']]]);
        $op = json_decode(base64_decode((string) preg_replace('/^.*group\t(\S+).*$/s', '$1', $agreed)), true);
        $args = $this->responder('group-args', (string) json_encode(['op' => $op, 'context' => $this->context()]))->output();
        $this->assertStringContainsString("seats\0".'{"title":"3年B組"}', $args);
        $this->assertStringNotContainsString('--group', $args);
    }

    /** ランチランダマイザーは、始めていなければ紹介して聞き、始めたあとの時刻の変更と止めるのは、そのまま行う */
    public function test_the_lunch_draw_is_introduced_first_and_then_changed_or_stopped_without_asking(): void
    {
        $did = fn (array $c, array $spec): string => $this->responder('actions', (string) json_encode(['context' => $c + $this->context(), 'answer' => json_encode(['reply' => '', 'settings' => [], 'groups' => [['op' => 'make', 'kind' => 'lunch', 'spec' => $spec]]])]))->output();
        $out = $did(['body' => 'ランチがいつも同じ顔ぶれなので、混ぜてほしい'], []);
        $this->assertStringNotContainsString("group\t", $out);
        $this->assertStringContainsString('『ランチランダマイザー』を使っていいですか', (string) base64_decode((string) preg_replace('/.*^reply\t(\S*).*/ms', '$1', $out)));
        $using = ['lunch' => ['group' => 1, 'bot' => 2, 'call' => '11:00', 'close' => '11:35', 'first' => '12:00']];
        $this->assertStringContainsString("group\t", $did(['body' => '声をかけるのを 10 時半にして'] + $using, ['call' => '10:30']));
        $this->assertStringContainsString("group\t", $did(['body' => 'ランチのくじは止めて'] + $using, ['stop' => true]));
        $this->assertStringContainsString('{"stop": true}', $this->responder('prompt', (string) json_encode(['body' => 'x'] + $using + $this->context()))->output());
    }

    /** 「作ってみませんか？」に「いいね」と答えた人に、同じことをもう一度聞かない */
    public function test_an_answer_to_any_way_of_asking_is_enough(): void
    {
        $did = fn (string $asked): string => $this->responder('actions', (string) json_encode(['context' => ['body' => 'いいね、やってみよう', 'before' => [['member_id' => $this->context()['ai_id'], 'body' => $asked]]] + $this->context(),
            'answer' => json_encode(['reply' => '', 'settings' => [], 'groups' => [['op' => 'make', 'kind' => 'lunch', 'spec' => []]]])]))->output();
        $this->assertStringContainsString("group\t", $did('『ランチランダマイザー』を作ってみませんか？'));
        $this->assertStringNotContainsString("group\t", $did('ランチのこと、もう少し教えてください'));
    }

    /** 中身の無いひな形を、オーナーの名前でみんなに届けない */
    public function test_a_topic_with_only_a_template_in_it_is_not_posted(): void
    {
        $did = fn (string $content): string => $this->responder('actions', (string) json_encode(['context' => ['body' => 'いいね、それで'] + $this->context(),
            'answer' => json_encode(['reply' => '', 'settings' => [], 'groups' => [['op' => 'make', 'kind' => 'topic', 'group' => '掲示板', 'spec' => ['title' => '行方の分からない人', 'content' => $content]]]])]))->output();
        $blank = $did("ここに 17 人の名前を書いてください。\n（例）山田太郎");
        $this->assertStringNotContainsString("group\t", $blank);
        $this->assertStringContainsString('中に書くことを、ここにそのまま書いてもらえますか', (string) base64_decode((string) preg_replace('/.*^reply\t(\S*).*/ms', '$1', $blank)));
        $this->assertStringContainsString("group\t", $did('5 月の連休に集まります。会場は駅前です。'));
    }

    public function test_a_secret_room_is_offered_only_where_nobody_else_reads(): void
    {
        $here = ['secret_rooms' => true, 'private' => true, 'owner_room' => 'http://localhost/groups/5'];
        $private = $this->responder('prompt', (string) json_encode($here + $this->context()))->output();
        $shared = $this->responder('prompt', (string) json_encode(['private' => false] + $here + $this->context()))->output();

        $this->assertStringNotContainsString('グループは隠せない', $private);
        $this->assertStringContainsString('"secret": true', $private);
        $this->assertStringNotContainsString('http://localhost/groups/5', $private);
        $this->assertStringContainsString('ほかのメンバーには見えない隠した部屋', $private);
        $this->assertStringContainsString('http://localhost/groups/5', $shared);

        // 全員が読める所で頼まれたら、作らずに、オーナーだけの管理人室へ案内する
        $answer = (string) json_encode(['reply' => '奥の間を作ります', 'groups' => [['op' => 'create', 'name' => '奥の間', 'secret' => true]], 'settings' => []]);
        $did = fn (bool $private): string => $this->responder('actions', (string) json_encode(['context' => ['private' => $private] + $here + $this->context(), 'answer' => $answer]))->output();
        $this->assertStringContainsString("group\t", $did(true));
        $this->assertStringNotContainsString("group\t", $did(false));
        $this->assertStringContainsString('http://localhost/groups/5', (string) base64_decode(explode("\t", trim($did(false)))[1]));

        $args = fn (array $op): array => explode("\0", $this->responder('group-args', (string) json_encode(['op' => $op, 'context' => $this->context()]))->output());
        $this->assertContains('--secret', $args(['op' => 'create', 'name' => '奥の間', 'secret' => true]));
        $this->assertNotContains('--secret', $args(['op' => 'create', 'name' => '写真部']));
        $this->assertContains('--secret=on', $args(['op' => 'update', 'group' => '奥の間', 'secret' => true]));
    }

    public function test_the_name_is_one_for_inside_and_outside_and_the_owners_name_is_asked_where_the_settings_list_has_it(): void
    {
        $prompt = fn (array $c): string => $this->responder('prompt', (string) json_encode($c + $this->context()))->output();
        $settings = "sns_name\tSNS の名前\t\"黒曜結社\"\nowner_name\tオーナーの呼び名\t\"オーナー\"\n";
        $this->assertStringContainsString('SNS の名前そのものを、正体と関係のない', $prompt([]));

        $new = $prompt(['settings' => $settings, 'member_name' => 'オーナー']);
        $this->assertStringContainsString('まだ「オーナー」のまま', $new);
        $this->assertStringNotContainsString('まだ「オーナー」のまま', $prompt(['settings' => $settings, 'member_name' => '総帥']));

        $answer = (string) json_encode(['reply' => 'はい', 'settings' => ['owner_name' => '総帥']], JSON_UNESCAPED_UNICODE);
        $done = $this->responder('actions', (string) json_encode(['context' => $this->context(), 'answer' => $answer]))->output();
        $this->assertStringContainsString("setting\towner_name\t".base64_encode('総帥'), $done);
    }

    public function test_how_to_invite_is_answered_only_after_the_address_is_decided(): void
    {
        $prompt = fn (string $url): string => $this->responder('prompt', (string) json_encode(['url' => $url] + $this->context()))->output();
        $local = $prompt('http://localhost:8080');
        $this->assertStringNotContainsString('localhost:8080/invite', $local);
        $this->assertStringContainsString('先に公開してアドレスを決めて', $local);
        $this->assertStringContainsString('https://sns.example.com/invite', $prompt('https://sns.example.com'));
        $this->assertTrue(Route::has('member.invite'));
        $this->assertSame('/invite', route('member.invite', absolute: false));
    }

    /** 2026-12-30 の点検: 英語にできることを案内せず、メールを使わない人も開ける、出ないも分かる、と答えた */
    public function test_the_manager_knows_languages_rosters_attendance_and_who_a_trial_is_for(): void
    {
        $prompt = $this->responder('prompt', (string) json_encode($this->context()))->output();
        foreach (['『表示と言語』で English', 'メールを使わない人は、お試しの間は開けない', '分かるのは「出る人」だけ', '名簿の部屋を作らない'] as $fact) {
            $this->assertStringContainsString($fact, $prompt);
        }
    }

    public function test_news_goes_to_a_topic_and_not_to_the_stock(): void
    {
        $prompt = $this->responder('prompt', (string) json_encode($this->context()))->output();
        $this->assertStringContainsString('時間とともに流れていく話に、Stock は使わない', $prompt);
        $this->assertStringContainsString('"kind": "topic"', $prompt);
        $op = ['op' => 'make', 'kind' => 'topic', 'group' => 'お知らせ', 'spec' => ['title' => '清掃', 'content' => '来月です']];
        $this->assertStringContainsString('--group=お知らせ', $this->responder('group-args', (string) json_encode(['op' => $op, 'context' => $this->context()]))->output());
    }

    public function test_a_trial_is_offered_first_and_an_sns_already_out_is_not_called_closed(): void
    {
        $prompt = fn (string $url): string => $this->responder('prompt', (string) json_encode(['url' => $url] + $this->context()))->output();
        $this->assertStringContainsString('お試しの公開を提案する', $prompt('http://localhost:8080'));
        $this->assertStringNotContainsString('お試しの公開を提案する', $prompt('https://sns.example.com'));
        $this->assertStringContainsString('公開をやめて', $prompt('https://sns.example.com'));
    }

    public function test_it_does_not_promise_read_receipts_or_phones_that_ring(): void
    {
        $first = $this->responder('prompt', (string) json_encode($this->context()))->output();
        $after = fn (string $body): string => $this->responder('followup', (string) json_encode(['context' => ['body' => $body] + $this->context(), 'answer' => '', 'done' => '- 作った', 'failed' => '']))->output();
        foreach ([$first, $after('回覧板のかわり。見た人が分かるようにして')] as $prompt) {
            $this->assertStringContainsString('既読・閲覧確認）は無い', $prompt);
            $this->assertStringContainsString('全員のスマホが鳴るわけではない', $prompt);
        }
        $this->assertStringNotContainsString('既読・閲覧確認', $after('写真部を作って'));
    }

    public function test_a_group_for_everyone_is_asked_for_by_name(): void
    {
        $args = fn (array $op): array => explode("\0", $this->responder('group-args', (string) json_encode(['op' => $op, 'context' => $this->context()]))->output());
        $this->assertContains('--everyone', $args(['op' => 'create', 'name' => '回覧板', 'everyone' => true]));
        $this->assertNotContains('--everyone', $args(['op' => 'create', 'name' => '写真部']));
        $this->assertNotContains('--everyone', $args(['op' => 'create', 'name' => '理事会', 'secret' => true, 'everyone' => true]));
        $this->assertContains('--everyone=on', $args(['op' => 'update', 'group' => '回覧板', 'everyone' => true]));
    }

    public function test_the_first_diary_is_suggested_only_once(): void
    {
        $url = '書く画面: http://localhost/diary/new';
        $this->assertStringContainsString($url, $this->responder('prompt', (string) json_encode($this->context([
            ['member_id' => 2, 'by' => '管理人', 'body' => 'いまは、日記やグループだけにしてあります。'],
        ])))->output());
        $this->assertStringNotContainsString($url, $this->responder('prompt', (string) json_encode($this->context([
            ['member_id' => 2, 'by' => '管理人', 'body' => '最初の日記を書いてみませんか。'],
        ])))->output());
    }

    public function test_a_line_break_written_as_letters_becomes_a_line_break(): void
    {
        $answer = (string) json_encode(['reply' => '作りました。\n見てください。'], JSON_UNESCAPED_UNICODE);
        $this->assertSame("作りました。\n見てください。", $this->responder('final', (string) json_encode(['reply' => '', 'answer' => $answer]))->output());
    }

    #[DataProvider('answers')]
    public function test_a_broken_answer_is_noticed(string $answer, bool $readable): void
    {
        $this->assertSame($readable, $this->responder('readable', $answer)->successful());
    }

    public static function answers(): array
    {
        return ['読める' => ['はい。{"reply": "しました"}', true], '括弧が多い' => ['{"reply": "しました", "groups": [{"op": "make"}}]}', false], '空' => ['', false]];
    }
}
