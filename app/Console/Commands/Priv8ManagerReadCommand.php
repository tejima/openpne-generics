<?php

namespace App\Console\Commands;

use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Reader\ManagerReader;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * priv8: 管理人への頼みを読む係（サーバーの外の機械で動かす Claude）が、SSH でサーバーの中から呼ぶ（manager-reader）。
 * 出すのは 1 行の JSON だけ。look と answer の中身は標準入力の JSON で受け取る。
 */
class Priv8ManagerReadCommand extends Command
{
    protected $signature = 'priv8:manager:read
        {step : wait（頼みが来るまで待つ）・look（読む）・answer（答える）・fail（読めなかった）}
        {id? : 頼みの番号（wait のほかで要る）}
        {--seconds=45 : wait で待つ秒数}';

    protected $description = 'priv8: 管理人への頼みを、サーバーの外の Claude に読んでもらうための受け渡し';

    public function handle(ManagerReader $reader): int
    {
        $id = (int) $this->argument('id');
        try {
            $out = match ($this->argument('step')) {
                'wait' => $this->wait($reader),
                'look' => ['results' => $reader->look($id, array_values((array) $this->stdin()))],
                'answer' => $this->done(fn () => $reader->answer($id, (array) $this->stdin())),
                'fail' => $this->done(fn () => $reader->fail($id)),
                default => ['error' => 'step は wait・look・answer・fail のどれかです。'],
            };
        } catch (ManagerRefused $e) {
            $out = ['error' => $e->getMessage()];
        }
        $this->output->writeln((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function wait(ManagerReader $reader): array
    {
        $until = microtime(true) + max(0, min(50, (int) $this->option('seconds')));
        do {
            $job = $reader->next();
            if ($job !== null) {
                return ['job' => $job];
            }
            usleep(700_000);
        } while (microtime(true) < $until);

        return ['job' => null];
    }

    /** @return array<string, mixed> */
    private function done(callable $do): array
    {
        $do();

        return ['ok' => true];
    }

    /** @throws ManagerRefused */
    private function stdin(): mixed
    {
        return json_decode((string) stream_get_contents(STDIN), true) ?? throw new ManagerRefused('標準入力の JSON が読めません。');
    }
}
