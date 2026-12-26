/**
 * priv8: 呼び名の試し（2026-12-02）。日本語の画面で「トーク」を「Flow」と呼ぶ（2026-12-04 フロー→Flow）。
 * 上流の lang/ja.json は書き換えず、読み込んだ辞書の上で置き換える（「トークン」はそのまま）。
 * 「ドキュメント」→「ストック」は priv8 の画面の文言で直接変えている。
 */
type Dictionary = Record<string, string>;

export function priv8Wording(dictionary: Dictionary): Dictionary {
    const out: Dictionary = {};
    for (const [key, value] of Object.entries(dictionary)) {
        out[key] = typeof value === 'string' ? value.replace(/トーク(?!ン)/g, 'Flow') : value;
    }
    return out;
}

export function withPriv8Wording<T extends Record<string, unknown>>(files: T): T {
    const out: Record<string, unknown> = { ...files };
    for (const [path, mod] of Object.entries(files)) {
        if (!path.endsWith('/ja.json')) continue;
        const m = mod as { default?: Dictionary } & Dictionary;
        // 素の辞書を渡す（ライブラリは素のオブジェクトを default に包んで読む）
        out[path] = priv8Wording(m.default ?? m);
    }
    return out as T;
}
