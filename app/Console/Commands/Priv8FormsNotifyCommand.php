<?php

namespace App\Console\Commands;

use App\Features\Priv8Forms\FormNotices;
use Illuminate\Console\Command;

/**
 * priv8: アンケートの締め切り前の催促と、作った人への回答のまとめ（App\Features\Priv8Forms\FormNotices、form-sns-notify）。
 * 毎時 routes/console.php が走らせる。
 */
class Priv8FormsNotifyCommand extends Command
{
    protected $signature = 'priv8:forms-notify';

    protected $description = 'priv8: アンケートの締め切り前の催促と、回答のまとめを通知する';

    public function handle(): int
    {
        if (! config('priv8.forms')) {
            $this->info('アンケートが切られているので、何もしない');

            return self::SUCCESS;
        }
        $now = now();
        $this->info('催促: '.FormNotices::remind($now).' 件・回答のまとめ: '.FormNotices::digest($now).' 件');

        return self::SUCCESS;
    }
}
