// @vitest-environment-options { "url": "https://sns.example.test/diary/new" }
import { Editor } from '@tiptap/core';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import { createComposeEditorOptions, serializeMarkdown } from './editor-extensions';
import { FieldKitInsert, insertRichKitUrl, KitInsertGroupContext } from './priv8-kit-insert';

vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));

const props: Record<string, unknown> = {};
vi.mock('@inertiajs/react', () => ({
    router: { visit: vi.fn() },
    usePage: () => ({ props }),
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
}));

const SITE = 'https://sns.example.test';
const card = (over: object) => ({ kind: 'form', id: 3, href: '/forms/3', title: '忘年会の出欠', line: '回答 3件', action: null, imageUrl: null, status: 'open', group: null, ...over });
const posted: unknown[] = [];
let answer: { status: number; body: unknown };

beforeEach(() => {
    posted.length = 0;
    answer = { status: 201, body: { card: card({ id: 9, href: '/forms/9' }) } };
    Object.assign(props, { priv8KitFusion: true, auth: { user: { id: 7 } } });
    vi.stubGlobal('fetch', async (url: string, init?: RequestInit) => {
        const { pathname, searchParams } = new URL(url, SITE);
        if (init?.method === 'POST') {
            posted.push(JSON.parse(String(init.body)));

            return new Response(JSON.stringify(answer.body), { status: answer.status });
        }
        const body =
            pathname === '/kit/create'
                ? { kinds: ['form', 'map', 'stock'], tickets: true }
                : pathname === '/kit/search'
                  ? { things: [card({ kind: 'stock', id: 5, href: '/stock/A_(b)', title: 'A (b)' })] }
                  : { things: searchParams.has('group') ? [card({ title: 'グループの出欠' })] : [card({ title: 'グループの出欠' }), card({ kind: 'map', id: 4, href: '/map/4', title: '会場', group: { id: 8, name: '調理班', href: '/g8' } })] };

        return new Response(JSON.stringify(body));
    });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const sent = vi.fn();

function Page({ initial = '' }: { initial?: string }) {
    const [value, setValue] = useState(initial);

    return (
        <TooltipProvider>
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    sent();
                }}
            >
                <KitInsertGroupContext value={{ id: 2, name: 'キャンプ' }}>
                    <textarea id="body" aria-label="書く欄" value={value} onChange={(event) => setValue(event.target.value)} />
                    <FieldKitInsert fieldId="body" value={value} onChange={setValue} />
                </KitInsertGroupContext>
            </form>
        </TooltipProvider>
    );
}

const body = () => document.getElementById('body') as HTMLTextAreaElement;
const open = () => fireEvent.click(screen.getByRole('button', { name: 'アンケートやマップを貼る' }));

test('設定がオフなら、ボタンは出ない', () => {
    props.priv8KitFusion = false;
    render(<Page />);

    expect(screen.queryByRole('button')).toBeNull();
});

test('選ぶと、カーソルの所に行を分けてリンクが入り、カーソルが続きに戻る', async () => {
    render(<Page initial="前後" />);
    body().focus();
    body().setSelectionRange(1, 1);
    open();
    // グループと自分の両方にある物は、1回だけ並べる
    expect(await screen.findAllByRole('button', { name: /グループの出欠/ })).toHaveLength(1);
    expect((await screen.findByRole('button', { name: /会場/ })).textContent).toContain('調理班 のメンバーだけが見られます');
    fireEvent.click(screen.getByRole('button', { name: /グループの出欠/ }));

    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(body().value).toBe(`前\n${SITE}/forms/3\n後`);
    await waitFor(() => expect(document.activeElement).toBe(body()));
    expect(body().value.slice(body().selectionStart)).toBe('後');
});

test('まだ触っていない欄には、最後に入れる', async () => {
    render(<Page initial="書いてある文" />);
    open();
    // チケットは作る画面へ。書きかけを残すため、別のタブで開く
    const tickets = await screen.findByRole('link', { name: /チケットを作る画面へ/ });
    expect([tickets.getAttribute('href'), tickets.getAttribute('target')]).toEqual(['/tickets', '_blank']);
    fireEvent.click(await screen.findByRole('button', { name: /会場/ }));

    expect(body().value).toBe(`書いてある文\n${SITE}/map/4 `);
});

test('題で探して貼れる', async () => {
    render(<Page />);
    open();
    fireEvent.change(await screen.findByRole('searchbox'), { target: { value: 'A' } });
    fireEvent.click(await screen.findByRole('button', { name: /A \(b\)/ }));

    expect(body().value).toBe(`${SITE}/stock/A_%28b%29 `);
});

test('その場で作ると、書きかけを送らずにリンクが入る', async () => {
    render(<Page />);
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'アンケートを作る' }));
    const make = () => screen.getByRole('button', { name: '作って貼る' });
    expect(make()).toHaveProperty('disabled', true);
    fireEvent.change(screen.getByLabelText('聞きたいこと'), { target: { value: '何時？' } });
    fireEvent.change(screen.getByLabelText('選択肢 1'), { target: { value: '10時' } });
    fireEvent.change(screen.getByLabelText('選択肢 2'), { target: { value: '12時' } });
    fireEvent.click(make());

    await waitFor(() => expect(body().value).toBe(`${SITE}/forms/9 `));
    expect(posted).toEqual([{ kind: 'form', title: '何時？', options: ['10時', '12時'], multiple: false, group: 2 }]);
    expect(sent).not.toHaveBeenCalled();
});

test('断られたら、理由を出して書いたものを残す', async () => {
    answer = { status: 422, body: { errors: { title: ['同じ名前のページがもうあります。'] } } };
    render(<Page />);
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'Stockを作る' }));
    fireEvent.change(screen.getByLabelText('ページの名前'), { target: { value: '水' } });
    fireEvent.change(screen.getByLabelText('本文'), { target: { value: '本文です' } });
    fireEvent.click(screen.getByRole('button', { name: '作って貼る' }));

    expect((await screen.findByRole('alert')).textContent).toBe('同じ名前のページがもうあります。');
    expect(screen.getByLabelText('ページの名前')).toHaveProperty('value', '水');
    expect(body().value).toBe('');
});

test('書式つきの欄では、字も行き先も URL のリンクとして入る', () => {
    const at = (markdown: string, pos: 'end' | number) => {
        const editor = new Editor({ element: document.createElement('div'), ...createComposeEditorOptions({ initialMarkdown: markdown, onChange: () => {} }) });
        editor.commands.setTextSelection(pos === 'end' ? editor.state.doc.content.size - 1 : pos);
        insertRichKitUrl(editor, `${SITE}/stock/a_b_c`);
        // 開き直しても、字と行き先が同じ 1 つのリンクのまま
        const again = new Editor({ element: document.createElement('div'), ...createComposeEditorOptions({ initialMarkdown: serializeMarkdown(editor), onChange: () => {} }) });
        const links = [...again.view.dom.querySelectorAll('a')].map((a) => [a.getAttribute('href'), a.textContent]);
        expect(links).toEqual([[`${SITE}/stock/a_b_c`, `${SITE}/stock/a_b_c`]]);

        return again.getText({ blockSeparator: '|' }).trim();
    };

    expect(at('', 'end')).toBe(`${SITE}/stock/a_b_c`);
    expect(at('答えてね', 'end')).toBe(`答えてね\n${SITE}/stock/a_b_c`);
    expect(at('前後', 2)).toBe(`前\n${SITE}/stock/a_b_c\n後`);
    expect(at('## 見出し', 'end')).toBe(`見出し ${SITE}/stock/a_b_c`);
});
