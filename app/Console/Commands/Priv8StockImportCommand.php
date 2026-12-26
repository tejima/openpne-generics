<?php

namespace App\Console\Commands;

use App\Features\Priv8Stock\Actions\ImportMediaWiki;
use App\Features\Priv8Stock\StockPage;
use App\Models\Member;
use Illuminate\Console\Command;

/**
 * priv8: よその MediaWiki の Stock（公開の api.php）を、この Stock に取り込む（App\Features\Priv8Stock\Actions\ImportMediaWiki）。
 * 全ページの今の本文と全部の画像。版の履歴は取らない。
 *
 *   php artisan priv8:stock-import https://wiki.example.org/wiki --member=1
 */
class Priv8StockImportCommand extends Command
{
    protected $signature = 'priv8:stock-import
        {url : 取り込み元の Wiki のアドレス（api.php の手前、例: https://wiki.example.org/wiki）}
        {--member= : 取り込んだ版の利用者にするメンバーの ID}
        {--scope=members : 取り込んだページの公開範囲（members か public）}
        {--replace : 同じ題のページ・画像があれば置き換える（無ければ飛ばす）}
        {--no-files : 画像を取り込まない}';

    protected $description = 'priv8: よその MediaWiki の全ページと画像を Stock に取り込む';

    public function handle(ImportMediaWiki $import): int
    {
        $member = Member::query()->find((int) $this->option('member'));
        if ($member === null) {
            $this->error('--member に、取り込んだ版の利用者にするメンバーの ID を渡してください');

            return self::FAILURE;
        }
        $scope = (string) $this->option('scope');
        if (! in_array($scope, StockPage::SCOPES, true)) {
            $this->error('--scope は members か public');

            return self::FAILURE;
        }

        $stats = $import->run(
            (string) $this->argument('url'),
            $member,
            $scope,
            (bool) $this->option('replace'),
            ! $this->option('no-files'),
            fn (string $line) => $this->line($line),
        );
        $this->info("ページ {$stats['pages']} 件（飛ばした {$stats['skipped']} 件）、画像 {$stats['files']} 枚（失敗 {$stats['fileErrors']} 枚）を取り込んだ");

        return self::SUCCESS;
    }
}
