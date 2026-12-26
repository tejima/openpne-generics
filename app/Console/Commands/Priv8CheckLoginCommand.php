<?php

namespace App\Console\Commands;

use App\Features\Priv8CheckLogin\CheckLogin;
use Illuminate\Console\Command;
use RuntimeException;

/** priv8: 画面の確認用のログインの、1回限りのリンクを出す（App\Features\Priv8CheckLogin\CheckLogin）。 */
class Priv8CheckLoginCommand extends Command
{
    protected $signature = 'priv8:check-login';

    protected $description = 'priv8: 画面の確認用の、見るだけのログインのリンクを出す（1回限り・5分。PRIV8_CHECK_LOGIN がオンのときだけ）';

    public function handle(CheckLogin $checkLogin): int
    {
        try {
            $this->line($checkLogin->issue());
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
