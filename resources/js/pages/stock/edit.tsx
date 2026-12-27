import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { StockContent, StockLayout, StockShell } from '@/components/priv8-stock-shell';
import { xsrfHeader } from '@/lib/csrf';
import { stockUrl } from '@/lib/priv8-stock-format';
import type { PageProps } from '@/types';
import type { StockEditProps } from './types';
import { WikitextEditor, type WikitextEditorHandle } from './wikitext-editor';

/**
 * priv8: Stock のページの編集（?action=edit）。Wikipedia のソース編集と同じく、ウィキテキストの欄・編集内容の要約・
 * 保存・「プレビューを表示」・「キャンセル」。MediaWiki の「変更を公開」は、非公開のページでも外に出るように読めるので、「保存」と書く（2026-12-27）。
 */
export default function StockEdit() {
    const { stock, page, content: initial, summary: initialSummary, baseRevisionId, fromRevision, redlink, errors, groupTags } = usePage<
        StockEditProps & PageProps & { errors: Record<string, string> }
    >().props;
    const editor = useRef<WikitextEditorHandle>(null);
    // 見たまま編集から「ソースを編集」に移ったときは、書きかけを引き継ぐ（同じ版から書いていたときだけ）
    const [content, setContent] = useState(() => {
        try {
            const key = `priv8-stock-draft:${page.title}`;
            const draft = JSON.parse(sessionStorage.getItem(key) ?? 'null') as { base: number | null; content: string } | null;
            sessionStorage.removeItem(key);
            return draft && draft.base === baseRevisionId && !fromRevision ? draft.content : initial;
        } catch {
            return initial;
        }
    });
    const [summary, setSummary] = useState(initialSummary);
    const [saving, setSaving] = useState(false);
    const [preview, setPreview] = useState<{ html: string } | null>(null);
    const [previewing, setPreviewing] = useState(false);
    const dirty = content !== initial;

    // 書きかけのまま離れようとしたら確かめる（MediaWiki と同じ）
    useEffect(() => {
        if (!dirty || saving) return;
        const onBeforeUnload = (e: BeforeUnloadEvent) => e.preventDefault();
        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [dirty, saving]);

    // 「公開ページの一覧」で新しく公開になるページがあるときは、サーバーが一度断る。ページの名前を見せて、確かめてから保存する
    const publishTitles = errors.publishTitles ? errors.publishTitles.split('|') : [];

    const save = (confirmPublish: string[] = []) => {
        setSaving(true);
        router.post(page.url, { content, summary, baseRevisionId, confirmPublish }, { onFinish: () => setSaving(false) });
    };

    const showPreview = async () => {
        setPreviewing(true);
        try {
            const response = await fetch('/stock-api/preview', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ title: page.title, content }),
            });
            if (response.ok) {
                setPreview((await response.json()) as { html: string });
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        } finally {
            setPreviewing(false);
        }
    };

    const heading = page.exists ? <>「{page.title}」を編集中</> : <>「{page.title}」を作成中</>;

    return (
        <StockShell stock={stock} page={page} tab="edit" heading={heading}>
            <Head title={`「${page.title}」を${page.exists ? '編集' : '作成'}中`} />

            {preview && (
                <div className="stock-preview">
                    <div className="stock-preview-note">
                        <b>プレビュー</b>：これはプレビューです。変更はまだ保存されていません！ <a href="#stock-editform">→ 編集欄へ移動</a>
                    </div>
                    <StockContent html={preview.html} />
                    <hr />
                </div>
            )}

            {!page.exists && (
                <div className="stock-notice">
                    {redlink ? 'リンク先のページはまだ存在しません。' : ''}ページを作成するには、下のボックスに本文を書いてください。書き方は
                    <Link href={stockUrl('ヘルプ:ウィキテキストの書き方')}>ヘルプ</Link>を見てください。
                </div>
            )}
            {fromRevision && (
                <div className="stock-notice warning">
                    <b>このページの古い版（版 {fromRevision}）を編集しています。</b>保存すると、それより新しい変更はすべて失われます（履歴には残ります）。
                </div>
            )}
            {errors.conflict && (
                <div className="stock-notice error">
                    <p>{errors.conflict}</p>
                    <p>
                        <a href={page.url}>最新の版を開く</a>（書きかけの本文は、先に写し取っておいてください）
                    </p>
                </div>
            )}
            {errors.content && <div className="stock-notice error">{errors.content}</div>}
            {publishTitles.length > 0 && (
                <div className="stock-notice warning">
                    <p>
                        <b>まだ保存していません。</b>保存すると、次のページがログインしていない人にも読めるようになります。
                    </p>
                    <ul>
                        {publishTitles.map((t) => (
                            <li key={t}>{t}</li>
                        ))}
                    </ul>
                    <button type="button" className="stock-button primary" disabled={saving} onClick={() => save(publishTitles)}>
                        公開して保存
                    </button>
                </div>
            )}
            {errors.title && <div className="stock-notice error">{errors.title}</div>}

            <form
                id="stock-editform"
                onSubmit={(e) => {
                    e.preventDefault();
                    save();
                }}
            >
                <div className="stock-toolbar" role="toolbar" aria-label="書式">
                    <button type="button" title="太字" onClick={() => editor.current?.wrap("'''", "'''", '太字')}>
                        <b>B</b>
                    </button>
                    <button type="button" title="斜体" onClick={() => editor.current?.wrap("''", "''", '斜体')}>
                        <i>I</i>
                    </button>
                    <button type="button" title="内部リンク" onClick={() => editor.current?.wrap('[[', ']]', 'ページ名')}>
                        リンク
                    </button>
                    <button type="button" title="見出し" onClick={() => editor.current?.insertLine('== 見出し ==')}>
                        見出し
                    </button>
                    <button type="button" title="箇条書き" onClick={() => editor.current?.insertLine('* ')}>
                        •
                    </button>
                    <button type="button" title="番号付きの箇条書き" onClick={() => editor.current?.insertLine('# ')}>
                        1.
                    </button>
                    <button
                        type="button"
                        title="表"
                        onClick={() => editor.current?.insertLine('{| class="wikitable"\n! 見出し1 !! 見出し2\n|-\n| 内容1 || 内容2\n|}')}
                    >
                        表
                    </button>
                    <button type="button" title="脚注" onClick={() => editor.current?.wrap('<ref>', '</ref>', '出典')}>
                        脚注
                    </button>
                    <span className="stock-toolbar-hint">@ でメンバー、# でグループ・ページ、[[ でページ</span>
                </div>
                <WikitextEditor
                    ref={editor}
                    value={initial}
                    onChange={setContent}
                    groups={groupTags ?? []}
                    label={`「${page.title}」の本文（ウィキテキスト）`}
                    placeholder={"== 見出し ==\n本文を書きます。[[ほかのページ]] へのリンク、'''太字'''。"}
                />

                <div className="stock-edit-options">
                    <label className="stock-summary">
                        <span>編集内容の要約:</span>
                        <input
                            type="text"
                            value={summary}
                            maxLength={500}
                            onChange={(e) => setSummary(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    save();
                                }
                            }}
                            placeholder="どこを・なぜ変えたかを短く"
                        />
                    </label>
                    {page.scope === 'public' && (
                        <p className="stock-edit-public">
                            <b>このページは外部に公開しています。</b>保存すると、すぐログインしていない人にも見えます。
                        </p>
                    )}
                    <p className="stock-edit-license">保存したページは、この SNS の参加者ならだれでも直せます。</p>
                    <div className="stock-edit-buttons">
                        <button type="submit" className="stock-button primary" disabled={saving}>
                            {saving ? '保存しています…' : '保存'}
                        </button>
                        <button type="button" className="stock-button" onClick={showPreview} disabled={previewing}>
                            {previewing ? 'プレビューを作っています…' : 'プレビューを表示'}
                        </button>
                        <Link href={page.exists ? page.url : stock.mainPageUrl} className="stock-cancel">
                            キャンセル
                        </Link>
                    </div>
                </div>
            </form>
        </StockShell>
    );
}

StockEdit.layout = () => StockLayout;
