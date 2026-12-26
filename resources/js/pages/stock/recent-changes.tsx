import { Head, Link, router, usePage } from '@inertiajs/react';
import { StockLayout, StockShell, StockUser, useStockDate } from '@/components/priv8-stock-shell';
import { stockSizeDiff, stockUrl } from '@/lib/priv8-stock-format';
import type { StockRevisionRef, StockShared } from './types';
import type { PageProps } from '@/types';

interface Change {
    id: number;
    createdAt: string | null;
    member: StockRevisionRef['member'];
    summary: string;
    size: number;
    title: string;
    url: string;
    parentId: number | null;
    isNew: boolean;
    isLatest: boolean;
    sizeDiff: number;
}

interface RecentChangesProps {
    stock: StockShared;
    days: number;
    changes: Change[];
    /** 特別:ウォッチリストのとき、ウォッチしているページ（最近の更新では null） */
    watchlist?: { title: string; url: string; exists: boolean }[] | null;
}

const DAY_CHOICES = [1, 3, 7, 14, 30];

/**
 * priv8: 特別:最近の更新（MediaWiki の RecentChanges。2026-12-20 提案 2）。日ごとに、新しい版から並べる。
 * 特別:ウォッチリスト（priv8-stock-features の (2)）も同じ画面で、ウォッチしているページの更新だけと、ウォッチしているページの一覧。
 */
export default function StockRecentChanges() {
    const date = useStockDate();
    const { stock, days, changes, watchlist } = usePage<PageProps & RecentChangesProps>().props;
    const heading = watchlist ? 'ウォッチリスト' : '最近の更新';
    const byDay = new Map<string, Change[]>();
    for (const c of changes) {
        // 「2026年12月20日 (日) 01:23」の日付の部分で分ける
        const day = date(c.createdAt).replace(/\s*\d{1,2}:\d{2}$/, '');
        byDay.set(day, [...(byDay.get(day) ?? []), c]);
    }

    return (
        <StockShell stock={stock} tab={null} heading={heading}>
            <Head title={heading} />
            {watchlist && <p>ウォッチしているページ（とそのノート）の更新です。ページのタブの ☆ で入れる・外すことができ、自分で編集したページは自動で入ります。ほかの人が直すと、SNS の通知に届きます。</p>}
            <p className="stock-history-legend">
                最近 {days} 日間の更新（{changes.length} 件）。表示する期間:{' '}
                {DAY_CHOICES.map((d, i) => (
                    <span key={d}>
                        {i > 0 && ' | '}
                        {d === days ? <strong>{d} 日</strong> : <Link href={`${stockUrl(heading === 'ウォッチリスト' ? '特別:ウォッチリスト' : '特別:最近の更新')}?days=${d}`}>{d} 日</Link>}
                    </span>
                ))}
            </p>
            {changes.length === 0 && <p className="stock-search-none">この期間の更新はありません。</p>}
            {[...byDay.entries()].map(([day, rows]) => (
                <section key={day}>
                    <h4>{day}</h4>
                    <ul className="stock-history">
                        {rows.map((r) => {
                            const diff = stockSizeDiff(r.sizeDiff);
                            return (
                                <li key={r.id}>
                                    <span className="stock-history-links">
                                        ({r.isNew ? '差分' : <Link href={`${r.url}?diff=${r.id}&oldid=${r.parentId}`}>差分</Link>} |{' '}
                                        <Link href={`${r.url}?action=history`}>履歴</Link>)
                                    </span>{' '}
                                    {r.isNew && <abbr title="新しいページ">新</abbr>}{' '}
                                    <Link href={r.isLatest ? r.url : `${r.url}?oldid=${r.id}`}>{r.title}</Link>
                                    ; <span className="stock-history-date">{date(r.createdAt).match(/\d{1,2}:\d{2}$/)?.[0]}</span>{' '}
                                    <span className={`stock-size-diff ${diff.tone} ${diff.strong ? 'strong' : ''}`}>{diff.text}</span> .. <StockUser member={r.member} />
                                    {r.summary && <span className="stock-comment"> ({r.summary})</span>}
                                </li>
                            );
                        })}
                    </ul>
                </section>
            ))}
            {watchlist && (
                <section>
                    <h2>ウォッチしているページ（{watchlist.length} 件）</h2>
                    {watchlist.length === 0 && <p className="stock-search-none">まだありません。ページのタブの ☆ で入れられます。</p>}
                    <ul className="stock-watchlist-pages">
                        {watchlist.map((w) => (
                            <li key={w.title}>
                                <Link href={w.url} className={w.exists ? undefined : 'new'}>
                                    {w.title}
                                </Link>{' '}
                                <button
                                    type="button"
                                    className="stock-link-button"
                                    onClick={() => router.post('/stock-api/watch', { title: w.title, watch: false }, { preserveScroll: true })}
                                >
                                    外す
                                </button>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </StockShell>
    );
}

StockRecentChanges.layout = () => StockLayout;
