import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useLayoutEffect, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { Priv8SnsHome } from '@/components/priv8-sns-home';
import { stockDate, stockUrl } from '@/lib/priv8-stock-format';
import { useDateFormat } from '@/lib/use-date-format';
import type { StockPageRef, StockRevisionRef, StockShared, StockTocItem } from '@/pages/stock/types';
import type { PageProps } from '@/types';

/**
 * priv8: Stock（/stock）の枠。Wikipedia の Vector 2022 を手本にする（2026-12-12）。SNS と揃えるのは
 * 左上の SNS へ戻るアイコンだけ。上に検索、題の下に「ページ／ノート」「閲覧／編集／履歴表示」のタブ、左に目次。
 * 色・字は resources/css/priv8-stock.css（.priv8-stock の中だけ）。
 */

export type StockTab = 'read' | 'edit' | 'history' | null;

/** 2026年12月12日 (土) 22:50（サイトの時刻で） */
export function useStockDate(): (iso: string | null) => string {
    const format = useDateFormat();

    return (iso) => (iso ? stockDate(format.siteDay(iso), format.clockTime(iso)) : '');
}

/** Page.layout から使う、何もしない枠（各画面が StockShell を自分で置く） */
export function StockLayout({ children }: { children: ReactNode }) {
    return children;
}

export function StockShell({
    stock,
    page,
    heading,
    tab = 'read',
    toc,
    subtitle,
    lastEdited,
    toolbar,
    onEdit,
    children,
}: {
    stock: StockShared;
    page?: StockPageRef;
    /** h1（無ければページの題） */
    heading?: ReactNode;
    tab?: StockTab;
    toc?: StockTocItem[];
    subtitle?: ReactNode;
    lastEdited?: StockRevisionRef | null;
    /** 見たまま編集の道具の帯（あればタブの段の代わりに、同じ高さで出す） */
    toolbar?: ReactNode;
    /** 「編集」を押したとき（見たまま編集。無ければソースの編集へ移る） */
    onEdit?: () => void;
    children: ReactNode;
}) {
    // Wikipedia と同じ白い紙にする。開いている間だけダークモードを外す
    useEffect(() => {
        const root = document.documentElement;
        const wasDark = root.classList.contains('dark');
        // SNS の見た目を通すとき（look-reach）は、明るさもその見た目のまま
        if (!(root.dataset.lookReach && root.dataset.look)) root.classList.remove('dark');
        root.classList.add('priv8-stock-root');
        return () => {
            root.classList.remove('priv8-stock-root');
            root.classList.toggle('dark', wasDark);
        };
    }, []);

    const hasToc = (toc?.length ?? 0) > 0;
    const date = useStockDate();
    // 虎縄は、SNS の中の人にだけ見せる
    const taped = stock.canEdit && page?.scope === 'public';

    return (
        <div className="priv8-stock">
            {taped && <StockPublicTape place="top" />}
            <StockHeader stock={stock} />
            <div className={`stock-page-container ${hasToc ? 'has-toc' : ''}`}>
                {hasToc && <StockToc toc={toc ?? []} />}
                <main className="stock-main" id="content">
                    <header className="stock-title-bar">
                        <h1 className="stock-firstHeading">{heading ?? page?.title}</h1>
                        {toolbar ?? (page && stock.canEdit && <StockTabs stock={stock} page={page} tab={tab} onEdit={onEdit} />)}
                    </header>
                    {hasToc && <StockTocInline toc={toc ?? []} />}
                    <div className="stock-body">
                        {page && tab === 'read' && <SiteSub />}
                        {page?.group && (
                            <div className="stock-group-note">
                                このページはグループ <Link href={page.group.url}>#{page.group.name}</Link> のページです（グループと同じ名前のページ。誰でも書けます）。
                            </div>
                        )}
                        {subtitle && <div className="stock-content-sub">{subtitle}</div>}
                        {children}
                    </div>
                    <footer className="stock-footer">
                        {lastEdited?.createdAt && <p>このページの最終更新日時は {date(lastEdited.createdAt)} です。</p>}
                        {page?.scope && page.exists && stock.canEdit && tab !== 'edit' && <StockPublicity key={`${page.title}:${page.scope}`} stock={stock} page={page} />}
                        <p>
                            <Link href={stock.mainPageUrl}>Stock について</Link>
                            <span aria-hidden> · </span>
                            <Link href="/">SNS へ戻る</Link>
                        </p>
                    </footer>
                </main>
            </div>
            {taped && <StockPublicTape place="bottom" />}
        </div>
    );
}

/**
 * ページの下の、公開か非公開か。「外部に公開する」は、もう一度確かめてから「公開ページの一覧」に載せる（stock-public-list）。
 */
function StockPublicity({ stock, page }: { stock: StockShared; page: StockPageRef }) {
    const [asking, setAsking] = useState(false);
    const [sending, setSending] = useState(false);
    const send = (open: boolean) =>
        router.post('/stock-api/publish', { title: page.title, public: open }, { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) });
    const list = stock.publicListUrl && <Link href={stock.publicListUrl}>公開ページの一覧</Link>;

    if (page.isPublicList) {
        return <p>この一覧そのものは非公開です（SNS の参加者だけが読めます）。</p>;
    }
    if (page.scope === 'public') {
        return (
            <p>
                このページは外部に公開しています（ログインしていない人も読めます）。{' '}
                <button type="button" className="stock-link-button" disabled={sending} onClick={() => send(false)}>
                    公開をやめる
                </button>
                <span aria-hidden> · </span>
                {list}
            </p>
        );
    }
    if (asking) {
        return (
            <div className="stock-publish-ask">
                <p>「{page.title}」の今の本文と、使っている画像を、ログインしていない人も読めるようになります。これからの編集も、保存するとすぐ外から見えます。</p>
                <p>
                    <button type="button" className="stock-button primary" disabled={sending} onClick={() => send(true)}>
                        外部に公開する
                    </button>{' '}
                    <button type="button" className="stock-button" disabled={sending} onClick={() => setAsking(false)}>
                        やめる
                    </button>
                </p>
            </div>
        );
    }

    return (
        <p>
            このページは非公開です（SNS の参加者だけが読めます）。{' '}
            <button type="button" className="stock-link-button" onClick={() => setAsking(true)}>
                外部に公開する
            </button>
            <span aria-hidden> · </span>
            {list}
        </p>
    );
}

/**
 * 外部に公開しているページの目印: 黄色と黒の虎縄の帯（stock-public-tape、2026-12-27）。
 * 上の帯はページの先頭、下の帯は画面の下にとどまるので、長いページのどこを見ていても必ず目に入る。
 * 中の人のための目印なので、ログインしていない人には出さない（同日）。
 */
function StockPublicTape({ place }: { place: 'top' | 'bottom' }) {
    return (
        <div className={`stock-public-tape is-${place}`} role={place === 'top' ? 'note' : undefined} aria-hidden={place === 'bottom' || undefined}>
            <span>
                <b>外部に公開中</b>
                <small>だれでも読めます</small>
            </span>
        </div>
    );
}

function SiteSub() {
    const { name } = usePage<PageProps>().props;

    return <div className="stock-site-sub">出典: {name} Stock</div>;
}

function StockHeader({ stock }: { stock: StockShared }) {
    const { auth } = usePage<PageProps>().props;
    const [menu, setMenu] = useState(false);
    const user = auth?.user ?? null;

    return (
        <header className="stock-header">
            {/* 広い画面では左（Wikipedia と同じ）、狭い画面では右上（SNS と同じ）。並びは CSS の order */}
            <div className="stock-header-menu">
                <button type="button" className="stock-menu-button" aria-label="メインメニュー" aria-expanded={menu} onClick={() => setMenu((v) => !v)}>
                    <svg viewBox="0 0 20 20" width="20" height="20" aria-hidden>
                        <path d="M2.5 5h15M2.5 10h15M2.5 15h15" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" />
                    </svg>
                </button>
                {menu && (
                    <nav className="stock-main-menu" aria-label="メインメニュー">
                        <div className="stock-main-menu-heading">メインメニュー</div>
                        <ul>
                            <li>
                                <Link href={stock.mainPageUrl}>メインページ</Link>
                            </li>
                            <li>
                                <Link href={stockUrl('特別:検索')}>検索</Link>
                            </li>
                            {stock.canEdit && (
                                <li>
                                    <Link href={stockUrl('特別:最近の更新')}>最近の更新</Link>
                                </li>
                            )}
                            {stock.publicListUrl && (
                                <li>
                                    <Link href={stock.publicListUrl}>公開ページの一覧</Link>
                                </li>
                            )}
                            <li>
                                <Link href={stockUrl('ヘルプ:ウィキテキストの書き方')}>ヘルプ</Link>
                            </li>
                        </ul>
                    </nav>
                )}
            </div>
            <div className="stock-header-start">
                {/* SNS と揃える唯一のもの: SNS へ戻るアイコン */}
                <Priv8SnsHome />
                <Link href={stock.mainPageUrl} className="stock-logo">
                    <span className="stock-wordmark">Stock</span>
                    <span className="stock-tagline">長く残すことを、みんなで書く</span>
                </Link>
            </div>
            <form className="stock-search" action={stockUrl('特別:検索')} method="get" role="search">
                <input type="search" name="search" placeholder="Stock内を検索" aria-label="Stock内を検索" autoComplete="off" />
                <button type="submit">検索</button>
            </form>
            <nav className="stock-user-links" aria-label="個人用ツール">
                {user ? (
                    <Link href={`/m${user.id}`} className="stock-user">
                        {user.imageUrl ? (
                            <img src={user.imageUrl} alt="" className="stock-avatar" />
                        ) : (
                            <span className="stock-avatar" style={{ '--stock-avatar-color': user.avatarColor ?? undefined } as CSSProperties}>
                                {Array.from(user.name)[0]}
                            </span>
                        )}
                        {user.name}
                    </Link>
                ) : null}
                {user ? (
                    <Link href={stockUrl('特別:ウォッチリスト')} className="stock-watchlist-link">
                        ウォッチリスト
                    </Link>
                ) : (
                    <a href={`/login`}>ログイン</a>
                )}
            </nav>
        </header>
    );
}

function StockTabs({ stock, page, tab, onEdit }: { stock: StockShared; page: StockPageRef; tab: StockTab; onEdit?: () => void }) {
    const subjectExists = page.isTalk ? page.otherExists : page.exists;
    const talkExists = page.isTalk ? page.exists : page.otherExists;
    const redlink = (url: string, exists: boolean) => (exists ? url : `${url}?action=edit&redlink=1`);

    return (
        <nav className="stock-tabs" aria-label="ページのタブ">
            <ul className="stock-tabs-left">
                <li className={!page.isTalk ? 'selected' : ''}>
                    <Link href={redlink(page.subjectUrl, subjectExists)} className={subjectExists ? '' : 'new'}>
                        ページ
                    </Link>
                </li>
                <li className={page.isTalk ? 'selected' : ''}>
                    <Link href={redlink(page.talkUrl, talkExists)} className={talkExists ? '' : 'new'}>
                        ノート
                    </Link>
                </li>
            </ul>
            <ul className="stock-tabs-right">
                <li className={tab === 'read' ? 'selected' : ''}>
                    <Link href={page.url}>閲覧</Link>
                </li>
                {stock.canEdit && onEdit && (
                    <li>
                        <a
                            href={`${page.url}?veaction=edit`}
                            onClick={(e) => {
                                if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;
                                e.preventDefault();
                                onEdit();
                            }}
                        >
                            編集
                        </a>
                    </li>
                )}
                {stock.canEdit && (
                    <li className={tab === 'edit' ? 'selected' : ''}>
                        <Link href={`${page.url}?action=edit`}>{page.exists ? (onEdit ? 'ソースを編集' : '編集') : '作成'}</Link>
                    </li>
                )}
                {page.exists && (
                    <li className={tab === 'history' ? 'selected' : ''}>
                        <Link href={`${page.url}?action=history`}>履歴表示</Link>
                    </li>
                )}
                {stock.canEdit && (
                    <li className="stock-watch">
                        <button
                            type="button"
                            className={page.watched ? 'is-watched' : undefined}
                            aria-pressed={page.watched ?? false}
                            title={page.watched ? 'このページをウォッチリストから外す' : 'このページをウォッチリストに入れる（直されたら通知が届きます）'}
                            onClick={() => router.post('/stock-api/watch', { title: page.title, watch: !page.watched }, { preserveScroll: true, preserveState: true })}
                        >
                            {page.watched ? '★' : '☆'}
                            <span className="sr-only">{page.watched ? 'ウォッチリストから外す' : 'ウォッチリストに入れる'}</span>
                        </button>
                    </li>
                )}
                {page.exists && stock.canEdit && (
                    <li>
                        <Link href={stockUrl(`特別:移動/${page.title}`)}>移動</Link>
                    </li>
                )}
            </ul>
        </nav>
    );
}

/** 左の目次（Vector 2022 と同じく、広い画面で左にとどまる） */
function StockToc({ toc }: { toc: StockTocItem[] }) {
    const [hidden, setHidden] = useState(false);
    const active = useActiveHeading(toc);

    return (
        <nav className="stock-toc" aria-label="目次">
            <div className="stock-toc-heading">
                <h2>目次</h2>
                <button type="button" onClick={() => setHidden((v) => !v)}>
                    {hidden ? '表示' : '非表示'}
                </button>
            </div>
            {!hidden && (
                <ul>
                    <li className="stock-toc-top">
                        <a href="#top" onClick={(e) => (e.preventDefault(), window.scrollTo({ top: 0 }))}>
                            ページ先頭
                        </a>
                    </li>
                    {toc.map((item) => (
                        <li key={item.id} className={`level-${item.level} ${active === item.id ? 'active' : ''}`}>
                            <a href={`#${item.id}`}>{item.text}</a>
                        </li>
                    ))}
                </ul>
            )}
        </nav>
    );
}

/** 狭い画面では題の下に畳んだ目次 */
function StockTocInline({ toc }: { toc: StockTocItem[] }) {
    return (
        <details className="stock-toc-inline">
            <summary>目次</summary>
            <ul>
                {toc.map((item) => (
                    <li key={item.id} className={`level-${item.level}`}>
                        <a href={`#${item.id}`} onClick={() => revealStockSection(document.getElementById(item.id))}>
                            {item.text}
                        </a>
                    </li>
                ))}
            </ul>
        </details>
    );
}

function useActiveHeading(toc: StockTocItem[]): string | null {
    const [active, setActive] = useState<string | null>(null);
    useEffect(() => {
        const onScroll = () => {
            let current: string | null = null;
            for (const item of toc) {
                const el = document.getElementById(item.id);
                if (el && el.getBoundingClientRect().top < 120) current = item.id;
            }
            setActive(current);
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => window.removeEventListener('scroll', onScroll);
    }, [toc]);

    return active;
}

/** スマートフォンの幅（Wikipedia のモバイル版と同じく、見出しで節を畳む） */
export const STOCK_NARROW_QUERY = '(max-width: 720px)';

export function useStockNarrow(): boolean {
    const [narrow, setNarrow] = useState(() => typeof window !== 'undefined' && window.matchMedia(STOCK_NARROW_QUERY).matches);
    useEffect(() => {
        const mq = window.matchMedia(STOCK_NARROW_QUERY);
        const onChange = () => setNarrow(mq.matches);
        mq.addEventListener('change', onChange);
        return () => mq.removeEventListener('change', onChange);
    }, []);
    return narrow;
}

function setSectionOpen(heading: Element, open: boolean) {
    heading.classList.toggle('is-open', open);
    heading.setAttribute('aria-expanded', String(open));
    for (let el = heading.nextElementSibling; el && el.tagName !== 'H2'; el = el.nextElementSibling) {
        el.classList.toggle('stock-section-hidden', !open);
    }
}

/** 畳んだ節の中のものを見せる（目次や脚注から跳んだとき、編集から戻ったとき） */
export function revealStockSection(target: Element | null): void {
    if (!target) return;
    const root = target.closest('.mw-parser-output');
    if (!root) return;
    let top: Element | null = target;
    while (top && top.parentElement !== root) top = top.parentElement;
    if (!top) return;
    let heading: Element | null = top;
    while (heading && !(heading.tagName === 'H2' && heading.classList.contains('stock-section-heading'))) heading = heading.previousElementSibling;
    if (heading && !heading.classList.contains('is-open')) setSectionOpen(heading, true);
}

/**
 * 本文（サーバーで Parsoid が作り、priv8 が整えた HTML）。サイト内のリンクは Inertia で開く。
 * collapsible: スマートフォンの幅では、Wikipedia のモバイル版と同じく見出し（h2）ごとに節を畳み、見出しを押すと開く。
 */
export function StockContent({ html, collapsible = false }: { html: string; collapsible?: boolean }) {
    const ref = useRef<HTMLDivElement>(null);
    const narrow = useStockNarrow();
    const fold = collapsible && narrow;

    useLayoutEffect(() => {
        const root = ref.current;
        if (!root) return;
        for (const h of Array.from(root.querySelectorAll(':scope > h2.stock-section-heading'))) {
            h.classList.remove('stock-section-heading', 'is-open');
            h.removeAttribute('role');
            h.removeAttribute('aria-expanded');
            h.removeAttribute('tabindex');
        }
        for (const el of Array.from(root.querySelectorAll(':scope > .stock-section-hidden'))) el.classList.remove('stock-section-hidden');
        if (!fold) return;
        for (const h of Array.from(root.querySelectorAll(':scope > h2'))) {
            h.classList.add('stock-section-heading');
            h.setAttribute('role', 'button');
            h.setAttribute('tabindex', '0');
            setSectionOpen(h, false);
        }
        // 見出しへのリンク（#見出し）で開いたときは、その節を開く
        const reveal = () => {
            const id = decodeURIComponent(window.location.hash.slice(1));
            const target = id ? document.getElementById(id) : null;
            if (target && root.contains(target)) {
                revealStockSection(target);
                if (target.classList.contains('stock-section-heading')) setSectionOpen(target, true);
                target.scrollIntoView();
            }
        };
        reveal();
        window.addEventListener('hashchange', reveal);
        return () => window.removeEventListener('hashchange', reveal);
    }, [html, fold]);

    const toggle = (heading: Element) => setSectionOpen(heading, !heading.classList.contains('is-open'));

    return (
        <div
            ref={ref}
            className="mw-parser-output"
            dangerouslySetInnerHTML={{ __html: html }}
            onKeyDown={(e) => {
                const h = (e.target as HTMLElement).closest('h2.stock-section-heading');
                if (h && (e.key === 'Enter' || e.key === ' ')) {
                    e.preventDefault();
                    toggle(h);
                }
            }}
            onClick={(e) => {
                const heading = (e.target as HTMLElement).closest('h2.stock-section-heading');
                if (heading && !(e.target as HTMLElement).closest('a')) {
                    toggle(heading);
                    return;
                }
                const a = (e.target as HTMLElement).closest('a');
                if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || a.hasAttribute('target')) return;
                const href = a.getAttribute('href');
                if (href?.startsWith('#')) {
                    // 脚注など、畳んだ節の中へ跳ぶ
                    revealStockSection(document.getElementById(decodeURIComponent(href.slice(1))));
                    return;
                }
                if (!href || !href.startsWith('/')) return;
                e.preventDefault();
                router.visit(href);
            }}
        />
    );
}

/** 利用者の名前（MediaWiki の「利用者名 (会話 | 投稿記録)」の代わりに、写真と名前で SNS のページへ） */
export function StockUser({ member }: { member: StockRevisionRef['member'] }) {
    if (!member) return <span className="stock-user-deleted">（退会したメンバー）</span>;

    return (
        <Link href={`/m${member.id}`} className="stock-mention">
            {member.imageUrl ? (
                <img src={member.imageUrl} alt="" className="stock-avatar" />
            ) : (
                <span className="stock-avatar" style={{ '--stock-avatar-color': member.avatarColor ?? undefined } as CSSProperties}>
                    {Array.from(member.name)[0]}
                </span>
            )}
            {member.name}
        </Link>
    );
}
