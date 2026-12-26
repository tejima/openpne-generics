<?php

// 外に公開する前の点検（openpne-publish check）。NG は直すまで公開しない。確認 は、オーナーに伝えて決めてもらう。
// 何も変えない。パスワードは出さない。

use App\Features\Auth\RegistrationMode;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\Hash;

$say = fn (string $level, string $what) => print("{$level}\t{$what}\n");
$fake = '/@(?:[^@]+\.)?(?:example\.(?:com|net|org|jp)|localhost|[^@]+\.(?:test|invalid|example|local))$/i';
$owner = Member::find((int) getenv('OWNER'));
$people = Member::query()->whereNotNull('email')->get();

// 入ってこられる人
$mode = RegistrationMode::current();
$open = $mode === RegistrationMode::Open;
$say($open && getenv('OPEN_OK') !== '1' ? 'NG' : ($open ? '確認' : 'OK'), '登録: '.__($mode->label(), [], 'ja')
    .($open ? '。URL を知った人はだれでもメンバーになれる。招待制に変えるか、オーナーがこのままと決めたら --open-registration-ok を付ける' : ''));

// 持ち主と管理者の守り
if ($owner === null) {
    $say('NG', 'オーナーのアカウントが見つからない');
} else {
    $initial = (string) getenv('INITIAL');
    $say($initial !== '' && Hash::check($initial, (string) $owner->password) ? 'NG' : 'OK',
        'オーナーのパスワード'.($initial !== '' && Hash::check($initial, (string) $owner->password)
            ? 'が、設置したときのまま。AI との会話に残っているので、オーナーが設定の画面で変える（新しいものを AI に教えない）' : 'は、設置したときから変わっている'));
    if (preg_match($fake, (string) $owner->email) === 1) {
        $say('確認', "オーナーのメールアドレスが仮のもの（{$owner->email}）。パスワードを忘れたときに自分で戻せないので、設定の画面で本物に変えるとよい");
    }
}
foreach ($people->filter(fn (Member $m) => $m->admin_granted_at !== null) as $admin) {
    if (! $admin->holdsSecondFactor()) {
        $say('確認', "管理者「{$admin->name}」は二段階認証を使っていない。設定の画面で入れておくとよい");
    }
}
$tests = $people->filter(fn (Member $m) => $m->id !== $owner?->id && preg_match($fake, (string) $m->email) === 1);
$say($tests->isEmpty() ? 'OK' : 'NG', $tests->isEmpty() ? '試験用のアカウントは無い'
    : '試験用らしいアカウントがある。管理画面で退会させるか、使う人の本物のメールアドレスにする: '.$tests->map(fn (Member $m) => "{$m->name}（ID {$m->id}）")->implode('、'));

// 試すための設定
$off = [
    'priv8.manager_power' => ['PRIV8_MANAGER_POWER', '管理人が、頼んだ人の権限を見ずに何でもできる'],
    'priv8.check_login' => ['PRIV8_CHECK_LOGIN', '確認用のログイン'],
    'priv8.payjp.fake' => ['PAYJP_FAKE', '支払ったことにする試験用の決済'],
];
foreach ($off as $key => [$env, $what]) {
    $say(config($key) ? 'NG' : 'OK', config($key) ? "{$what}設定がオン。.env の {$env} を false にする" : "{$what}設定はオフ");
}
if (config('openpne.security.operator_raw_html')) {
    $say('確認', '管理者が、ページに生の HTML を入れられる設定がオン（OPENPNE_OPERATOR_RAW_HTML）');
}
if (config('priv8.house')) {
    $say('確認', '「AI の家」がオン。住んでいる AI の会社に、家の中の会話が送られる');
}

// 外から見えるもの、外へ出ていくもの
$settings = app(SnsSettingService::class);
foreach ([[SnsSettingKey::DiaryAllowWebPublic, '日記'], [SnsSettingKey::TimelineAllowWebPublic, 'タイムライン']] as [$key, $what]) {
    if ($settings->get($key)) {
        $say('確認', "メンバーが選ぶと、{$what}をログインしていない人にも見せられる（管理画面の設定で止められる）");
    }
}
if (in_array($engine = (string) getenv('WATCH'), ['claude', 'codex'], true)) {
    $say('確認', "管理人は、管理人室に書いたほかのメンバーにも返事をする。考えるのはオーナーの {$engine} なので、その契約の枠を使い、会話はその会社に送られる");
}
$say('確認', '通信は Cloudflare を通る。メンバーの情報と投稿は、この PC の中に置かれる。PC を止めると SNS も止まる');
echo "点検おわり\n";
