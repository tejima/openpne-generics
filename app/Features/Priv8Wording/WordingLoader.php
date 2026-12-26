<?php

namespace App\Features\Priv8Wording;

use Illuminate\Contracts\Translation\Loader;

/**
 * priv8: 呼び名の試し（2026-12-02）。サーバーが作る日本語の文言（通知・メールなど）でも
 * 「トーク」を「Flow」と呼ぶ（2026-12-04 フロー→Flow）。画面側は resources/js/lib/priv8-wording.ts。
 * 上流の lang/ja.json は書き換えず、読み込んだ辞書の上で置き換える（「トークン」はそのまま）。
 */
class WordingLoader implements Loader
{
    public function __construct(private Loader $inner) {}

    public static function reword(string $text): string
    {
        return (string) preg_replace('/トーク(?!ン)/u', 'Flow', $text);
    }

    /** @return array<mixed> */
    public function load($locale, $group, $namespace = null)
    {
        $lines = $this->inner->load($locale, $group, $namespace);
        if ($locale !== 'ja' || ! config('priv8.flow_wording')) {
            return $lines;
        }
        array_walk_recursive($lines, function (&$line) {
            if (is_string($line)) {
                $line = self::reword($line);
            }
        });

        return $lines;
    }

    public function addNamespace($namespace, $hint)
    {
        $this->inner->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path)
    {
        $this->inner->addJsonPath($path);
    }

    public function namespaces()
    {
        return $this->inner->namespaces();
    }

    /** @param array<mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
