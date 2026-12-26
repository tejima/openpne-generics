#!/bin/sh
# openpne-report try の中身。コンテナの中だけで動く。/tmp/try は、コンテナを消すと一緒に消える
set -eu
mkdir -p /tmp/try/storage/app /tmp/try/storage/logs /tmp/try/storage/framework/cache/data /tmp/try/storage/framework/sessions /tmp/try/storage/framework/views
touch /tmp/try/database.sqlite
php artisan migrate --force
php artisan openpne:install
php artisan tinker --execute='
  // 本物のデータベースに書かないよう、使い捨ての方につながっているときだけ作る
  if (DB::connection()->getDatabaseName() !== "/tmp/try/database.sqlite") { throw new RuntimeException("使い捨てのデータベースではない"); }
  $visibility = App\Models\Profile::query()->get()->filter(fn ($p) => $p->is_edit_public_flag)
    ->mapWithKeys(fn ($p) => [$p->getKey() => $p->visibilityOptions()[0]->value])->all();
  foreach (["sakura" => "さくら", "haruto" => "はると", "mio" => "みお"] as $id => $name) {
    app(App\Actions\Fortify\CreateNewMember::class)->create(["email" => "$id@example.com", "name" => $name,
      "password" => "trial-pass-7391", "password_confirmation" => "trial-pass-7391", "visibility" => $visibility]);
  }
  Artisan::call("openpne:admin:grant", ["member" => "sakura@example.com"]);'
php artisan priv8:group:create 週末の会 --by=sakura@example.com --member=haruto@example.com --member=mio@example.com
: > /tmp/try/storage/logs/laravel.log # ここまでの準備の記録は、不具合と関係ない
cd public
exec php -S "0.0.0.0:$PORT" -t . ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
