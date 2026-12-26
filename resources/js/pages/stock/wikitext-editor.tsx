import { autocompletion, type Completion, type CompletionContext, type CompletionResult } from '@codemirror/autocomplete';
import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands';
import { HighlightStyle, StreamLanguage, syntaxHighlighting, type StringStream } from '@codemirror/language';
import { highlightSelectionMatches, searchKeymap } from '@codemirror/search';
import { EditorState } from '@codemirror/state';
import { EditorView, keymap, placeholder as placeholderExt } from '@codemirror/view';
import { tags } from '@lezer/highlight';
import { forwardRef, useEffect, useImperativeHandle, useRef } from 'react';
import { candidatesUrlFor } from '@/lib/mention-candidates-url';
import { kitMembersEndpoint } from '@/lib/priv8-kit';
import { uploadStockImage } from '@/lib/priv8-stock-upload';
import { stockTrigger } from '@/lib/priv8-stock-format';
import { groupTagCandidates, type GroupTagGroup } from '@/lib/group-tags';

/**
 * priv8: ウィキテキストの編集欄（CodeMirror 6、2026-12-12: 編集欄は CodeMirror）。Wikipedia の編集欄と同じく
 * 見出し・太字・リンク・テンプレート・タグに色を付ける。同時編集（priv8-stock-realtime）はこの欄に Yjs を載せる。
 *
 * SNS とのつなぎ: 「@」でメンバー → [[利用者:12|@名前]]、「#」でグループ → [[グループ:3|#名前]] と Stock のページ、
 * 「[[」で Stock のページの候補を出す。
 */

export interface WikitextEditorHandle {
    /** 選んでいる字を前後で囲む（無ければ見本の字を入れて選ぶ） */
    wrap: (before: string, after: string, sample: string) => void;
    /** 行の頭に入れる（見出し・箇条書き） */
    insertLine: (text: string) => void;
    focus: () => void;
}

interface StockState {
    comment: boolean;
}

const wikitextLanguage = StreamLanguage.define<StockState>({
    name: 'wikitext',
    startState: () => ({ comment: false }),
    token(stream: StringStream, state: StockState): string | null {
        if (state.comment) {
            if (stream.skipTo('-->')) {
                stream.match('-->');
                state.comment = false;
            } else {
                stream.skipToEnd();
            }
            return 'comment';
        }
        if (stream.sol()) {
            if (stream.match(/^(={1,6})[^=].*\1\s*$/)) return 'heading';
            if (stream.match(/^[*#:;]+/)) return 'keyword';
            if (stream.match(/^(\{\||\|\}|\|-|\|\+|!|\|)/)) return 'meta';
            if (stream.match(/^-{4,}/)) return 'meta';
        }
        if (stream.match('<!--')) {
            state.comment = true;
            return 'comment';
        }
        if (stream.match(/^'''[^'\n]+'''/)) return 'strong';
        if (stream.match(/^''[^'\n]+''/)) return 'em';
        if (stream.match(/^\[\[[^\]\n]*\]\]/)) return 'link';
        if (stream.match(/^\{\{\{[^}\n]*\}\}\}/)) return 'variableName';
        if (stream.match(/^\{\{[^}\n]*\}\}/)) return 'string';
        if (stream.match(/^\[(https?:)?\/\/[^\]\n]*\]/)) return 'url';
        if (stream.match(/^<\/?[A-Za-z][^>\n]*>/)) return 'tag';
        if (stream.match(/^~{3,5}/)) return 'meta';
        stream.next();
        stream.eatWhile(/[^'[{<~\n]/);
        return null;
    },
});

const wikitextHighlight = HighlightStyle.define([
    { tag: tags.heading, color: '#000', fontWeight: 'bold' },
    { tag: tags.keyword, color: '#0a5', fontWeight: 'bold' },
    { tag: tags.meta, color: '#a11' },
    { tag: tags.comment, color: '#72777d', fontStyle: 'italic' },
    { tag: tags.strong, fontWeight: 'bold' },
    { tag: tags.emphasis, fontStyle: 'italic' },
    { tag: tags.link, color: '#36c' },
    { tag: tags.string, color: '#a55858' },
    { tag: tags.variableName, color: '#a55858', fontWeight: 'bold' },
    { tag: tags.url, color: '#36c' },
    { tag: tags.tagName, color: '#14866d' },
]);

interface MemberCandidate {
    id: number;
    name: string;
}

async function fetchJson<T>(url: string, signal?: AbortSignal): Promise<T | null> {
    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });
        return response.ok ? ((await response.json()) as T) : null;
    } catch {
        return null;
    }
}

function snsCompletions(groups: GroupTagGroup[]) {
    return async (context: CompletionContext): Promise<CompletionResult | null> => {
        const line = context.state.doc.lineAt(context.pos);
        const before = line.text.slice(0, context.pos - line.from);
        const trigger = stockTrigger(before);
        if (!trigger) return null;
        const from = line.from + trigger.from;
        const q = trigger.query;
        const options: Completion[] = [];

        if (trigger.kind === '@') {
            const body = await fetchJson<{ candidates?: MemberCandidate[] }>(candidatesUrlFor(kitMembersEndpoint(), q));
            for (const m of body?.candidates ?? []) {
                options.push({ label: `@${m.name}`, detail: 'メンバー', apply: `[[利用者:${m.id}|@${m.name}]]`, type: 'variable' });
            }
        }
        if (trigger.kind === '#') {
            // グループは # の候補の決まり（以前の名前・一覧に出さないグループ・ページ・メンバーを除く）で
            for (const g of groupTagCandidates(groups.filter((g) => !g.marker && !g.href), q)) {
                options.push({ label: `#${g.name}`, detail: 'グループ', apply: `[[グループ:${g.id}|#${g.name}]]`, type: 'class' });
            }
        }
        if (trigger.kind === '#' || trigger.kind === '[[') {
            const pages = await fetchJson<{ title: string }[]>(`/stock-api/suggest?q=${encodeURIComponent(q)}`);
            for (const p of pages ?? []) {
                options.push({ label: trigger.kind === '#' ? `#${p.title}` : p.title, detail: 'Stock のページ', apply: `[[${p.title}]]`, type: 'text' });
            }
            if (trigger.kind === '[[' && q.trim() !== '' && !(pages ?? []).some((p) => p.title === q.trim())) {
                options.push({ label: q.trim(), detail: '新しいページ（赤リンク）', apply: `[[${q.trim()}]]`, type: 'text' });
            }
        }

        // 「[[」で入れたとき、後ろにもう「]]」があれば食う
        const after = context.state.doc.sliceString(context.pos, Math.min(line.to, context.pos + 2));
        const to = trigger.kind === '[[' && after === ']]' ? context.pos + 2 : context.pos;

        return options.length > 0 ? { from, to, options, filter: false } : null;
    };
}

function insertUploads(view: EditorView, list: File[], at: number | null, event: Event): boolean {
    const files = list.filter((f) => f.type.startsWith('image/'));
    if (files.length === 0) return false;
    event.preventDefault();
    void (async () => {
        let pos = at ?? view.state.selection.main.head;
        for (const file of files) {
            const result = await uploadStockImage(file);
            if ('error' in result) {
                window.alert(result.error);
                return;
            }
            const line = view.state.doc.lineAt(Math.min(pos, view.state.doc.length));
            const text = `${line.text === '' ? '' : '\n'}[[ファイル:${result.name}|thumb]]\n`;
            const insertAt = line.text === '' ? line.from : line.to;
            view.dispatch({ changes: { from: insertAt, insert: text }, selection: { anchor: insertAt + text.length } });
            pos = insertAt + text.length;
        }
    })();
    return true;
}

export const WikitextEditor = forwardRef<
    WikitextEditorHandle,
    { value: string; onChange: (value: string) => void; groups: GroupTagGroup[]; placeholder?: string; label: string }
>(function WikitextEditor({ value, onChange, groups, placeholder, label }, ref) {
    const host = useRef<HTMLDivElement>(null);
    const view = useRef<EditorView | null>(null);
    const changeRef = useRef(onChange);
    changeRef.current = onChange;

    useEffect(() => {
        if (!host.current) return;
        const v = new EditorView({
            parent: host.current,
            state: EditorState.create({
                doc: value,
                extensions: [
                    history(),
                    keymap.of([...defaultKeymap, ...historyKeymap, ...searchKeymap, indentWithTab]),
                    EditorView.lineWrapping,
                    wikitextLanguage,
                    syntaxHighlighting(wikitextHighlight),
                    highlightSelectionMatches(),
                    autocompletion({ override: [snsCompletions(groups)], activateOnTyping: true, icons: false }),
                    placeholder ? placeholderExt(placeholder) : [],
                    EditorView.contentAttributes.of({ 'aria-label': label, spellcheck: 'false', autocapitalize: 'off' }),
                    EditorView.domEventHandlers({
                        // 画像を貼り付け・ドラッグすると、上げて [[ファイル:名前|thumb]] を入れる（質問はしない）
                        paste: (event, v) => insertUploads(v, Array.from(event.clipboardData?.files ?? []), null, event),
                        drop: (event, v) => insertUploads(v, Array.from(event.dataTransfer?.files ?? []), v.posAtCoords({ x: event.clientX, y: event.clientY }), event),
                    }),
                    EditorView.updateListener.of((u) => {
                        if (u.docChanged) changeRef.current(u.state.doc.toString());
                    }),
                ],
            }),
        });
        view.current = v;
        return () => {
            v.destroy();
            view.current = null;
        };
        // 中身は最初の一回だけ渡す（あとは欄が持つ）
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useImperativeHandle(ref, () => ({
        wrap(before, after, sample) {
            const v = view.current;
            if (!v) return;
            const { from, to } = v.state.selection.main;
            const text = from === to ? sample : v.state.sliceDoc(from, to);
            v.dispatch({
                changes: { from, to, insert: before + text + after },
                selection: { anchor: from + before.length, head: from + before.length + text.length },
            });
            v.focus();
        },
        insertLine(text) {
            const v = view.current;
            if (!v) return;
            const line = v.state.doc.lineAt(v.state.selection.main.head);
            const prefix = line.text === '' ? '' : '\n';
            const at = line.text === '' ? line.from : line.to;
            v.dispatch({ changes: { from: at, insert: prefix + text }, selection: { anchor: at + prefix.length + text.length } });
            v.focus();
        },
        focus() {
            view.current?.focus();
        },
    }));

    return <div ref={host} className="stock-editor" />;
});
