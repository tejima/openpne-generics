<?php

namespace App\Console\Commands;

use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8SecretRoom\SeesSecretRooms;
use App\Features\Priv8Site\SiteValues;
use App\Models\Member;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** priv8: 同じ PC の見張り役（openpne-ai）が、管理人室で話すための口（manager-local、LocalReader）。出すのは 1 行の JSON だけ。本文は標準入力 */
class Priv8ManagerRoomCommand extends Command
{
    use SeesSecretRooms;

    protected $signature = 'priv8:manager:room
        {step : start（設置した直後の支度）・next（次の頼みを待つ）・reply（返事）・done（返事をせずに閉じる）・call（メンションして話しかける）}
        {id? : next で受けた頼みの番号（reply・done）}
        {--member= : start ではオーナー、call では話しかける相手の ID}
        {--ai= : start で、管理人にする AI アカウントの ID}
        {--no-words : start で、書かれたことを読む AI がいない}
        {--seconds=0 : next で待つ秒数}';

    protected $description = 'priv8: 管理人室での会話を、この SNS を入れた AI に受け渡す';

    public function handle(LocalReader $reader, ManagerTopic $topic): int
    {
        SecretRooms::actAs(app(ManagerDesk::class)->manager()); // オーナーの部屋にも、管理人として入る
        $id = (int) $this->argument('id');
        try {
            $out = match ($this->argument('step')) {
                'start' => $this->start($topic),
                'next' => ['job' => $this->next($reader)],
                'reply' => $this->done(fn () => $reader->reply($id, $this->stdin())),
                'done' => $this->done(fn () => $reader->done($id)),
                'call' => $this->done(fn () => $reader->call($this->member(), $this->stdin())),
                default => throw new ManagerRefused('step は start・next・reply・done・call のどれかです。'),
            };
        } catch (ManagerRefused $e) {
            $out = ['error' => $e->getMessage()];
        }
        $this->output->writeln((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return isset($out['error']) ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function start(ManagerTopic $topic): array
    {
        $owner = $this->member();
        $ai = Member::query()->where('owner_member_id', $owner->getKey())->find((int) $this->option('ai'));
        if ($ai !== null && app(SiteValues::class)->get(ManagerDesk::RENAMED) === null && ! in_array($ai->name, ManagerDesk::NAMES, true)) {
            app(SiteValues::class)->set(ManagerDesk::RENAMED, ['id' => (int) $ai->getKey(), 'name' => $ai->name]);
        }
        $started = $topic->open($owner, ! $this->option('no-words'));
        $room = app(ManagerRoom::class)->ensure($owner) ?? throw new ManagerRefused('管理人室を作れませんでした。');

        return ['room' => (int) $room->getKey(), 'topic' => ManagerTopic::topic()?->getKey(), 'started' => $started];
    }

    /** @return array<string, mixed>|null */
    private function next(LocalReader $reader): ?array
    {
        $until = microtime(true) + max(0, min(50, (int) $this->option('seconds')));
        while (($job = $reader->next()) === null && microtime(true) < $until) {
            usleep(1_000_000);
        }

        return $job;
    }

    /** @throws ManagerRefused */
    private function member(): Member
    {
        return Member::query()->find((int) $this->option('member')) ?? throw new ManagerRefused('--member のメンバーがいません。');
    }

    private function stdin(): string
    {
        return (string) stream_get_contents(STDIN);
    }

    /** @return array{ok: true} */
    private function done(callable $do): array
    {
        $do();

        return ['ok' => true];
    }
}
