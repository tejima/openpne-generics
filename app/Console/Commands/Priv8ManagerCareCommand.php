<?php

namespace App\Console\Commands;

use App\Features\Priv8Manager\Care\ManagerCare;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8SecretRoom\SeesSecretRooms;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** priv8: 同じ PC の見張り役（openpne-ai）が、参加者の世話をするための口（manager-care、ManagerCare） */
class Priv8ManagerCareCommand extends Command
{
    use SeesSecretRooms;

    protected $signature = 'priv8:manager:care
        {step : greet（新しい人を出迎える）・rounds（見回りの依頼文を出す。見るものが無ければ何も出さない）・report（標準入力の AI の答えを受け取る）・switch（オン・オフ）}
        {what? : switch で、greet か rounds。省くと今の値を JSON で出す}
        {value? : switch で、on か off}';

    protected $description = 'priv8: 管理人の、新しい人の出迎えと見回り';

    public function handle(ManagerCare $care): int
    {
        if (! ManagerCare::enabled()) {
            return $this->say('{"error":"off"}', self::FAILURE);
        }
        SecretRooms::actAs(app(ManagerDesk::class)->manager()); // オーナーの部屋にも、管理人として入る
        try {
            return match ($this->argument('step')) {
                'greet' => $this->say((string) json_encode(['greeted' => $care->greet()])),
                'rounds' => $this->say($care->rounds() ?? ''),
                'report' => $this->say((string) json_encode(['found' => $care->report((string) stream_get_contents(STDIN))])),
                'switch' => $this->switch($care),
                default => $this->say('{"error":"step"}', self::FAILURE),
            };
        } catch (ManagerRefused $e) {
            return $this->say((string) json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE), self::FAILURE);
        }
    }

    private function switch(ManagerCare $care): int
    {
        $what = $this->argument('what');
        if ($what !== null) {
            if (! in_array($what, ['greet', 'rounds'], true)) {
                return $this->say('{"error":"what"}', self::FAILURE);
            }
            $care->put($what, in_array(strtolower(trim((string) $this->argument('value'))), ['1', 'true', 'on', 'yes'], true));
        }

        return $this->say((string) json_encode($care->switches()));
    }

    private function say(string $out, int $code = self::SUCCESS): int
    {
        if ($out !== '') {
            $this->output->writeln($out, OutputInterface::OUTPUT_RAW);
        }

        return $code;
    }
}
