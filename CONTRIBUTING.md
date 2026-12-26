# 開発に加わる

Issue も Pull request も日本語で書いてください。英語でもかまいません（*English is welcome too*）。

## 不具合と要望

[Issues](https://github.com/tejima/openpne-generics/issues) に書いてください。脆弱性だけは、公開の Issue ではなく [SECURITY.md](SECURITY.md) の方法で知らせてください。

ここで足した機能の不具合は、上流の OpenPNE ではなく、このリポジトリに知らせてください。

## 変更を送る

1. 動かし方は [はじめかた](docs/getting-started.ja.md) にあります。開発の細かい話は [docs/developing.md](docs/developing.md)（英語）です
2. 上流の OpenPNE の変更を取り込み続けるので、上流のファイルへの変更は小さくし、足すものは新しいファイルに置きます（`app/Features/Priv8*`、`resources/js/**/priv8-*`、`routes/priv8.php`）
3. 新しい機能は `config/priv8.php` に設定を足し、既定はオフにします。オンとオフの両方のテストを `tests/Feature/Priv8/` に書きます
4. 送る前に、触った所のテストを流します

```bash
docker compose exec app php artisan test --parallel tests/Feature/Priv8 tests/Feature/Architecture
docker compose exec vite npm run type-check
docker compose exec vite npm run lint
```

送られた変更は、このリポジトリと同じ Apache License 2.0 で受け取ります。
