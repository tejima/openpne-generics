import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { StockLayout, StockShell, StockUser, useStockDate } from '@/components/priv8-stock-shell';
import { stockBytes, stockSizeDiff } from '@/lib/priv8-stock-format';
import type { StockHistoryProps } from './types';
import type { PageProps } from '@/types';

/** priv8: Stock のページの履歴（?action=history）。MediaWiki と同じ並びで、2つの版を選んで比べる。 */
export default function StockHistory() {
    const date = useStockDate();
    const { stock, page, revisions } = usePage<PageProps & StockHistoryProps>().props;
    const [oldId, setOldId] = useState<number | null>(revisions[1]?.id ?? null);
    const [newId, setNewId] = useState<number | null>(revisions[0]?.id ?? null);

    const compare = () => {
        if (oldId && newId) router.visit(`${page.url}?diff=${newId}&oldid=${oldId}`);
    };

    return (
        <StockShell stock={stock} page={page} tab="history" heading={<>「{page.title}」の版間の差分の履歴</>}>
            <Head title={`「${page.title}」の版間の差分の履歴`} />
            <div className="stock-history-legend">
                凡例: (最新) = 最新版との比較、(前) = 直前の版との比較。比べる2つの版を選んで「選択した版同士を比較」を押してください。
            </div>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    compare();
                }}
            >
                <button type="submit" className="stock-button" disabled={revisions.length < 2}>
                    選択した版同士を比較
                </button>
                <ul className="stock-history">
                    {revisions.map((r) => {
                        const diff = stockSizeDiff(r.sizeDiff);
                        return (
                            <li key={r.id} className={r.isLatest ? 'is-latest' : ''}>
                                <span className="stock-history-links">
                                    ({r.isLatest ? '最新' : <Link href={`${page.url}?diff=cur&oldid=${r.id}`}>最新</Link>} |{' '}
                                    {r.isFirst ? '前' : <Link href={`${page.url}?diff=prev&oldid=${r.id}`}>前</Link>})
                                </span>
                                <input
                                    type="radio"
                                    name="oldid"
                                    aria-label={`版 ${r.id} を古い側に`}
                                    checked={oldId === r.id}
                                    disabled={newId !== null && r.id >= newId}
                                    onChange={() => setOldId(r.id)}
                                />
                                <input
                                    type="radio"
                                    name="diff"
                                    aria-label={`版 ${r.id} を新しい側に`}
                                    checked={newId === r.id}
                                    disabled={oldId !== null && r.id <= oldId}
                                    onChange={() => setNewId(r.id)}
                                />
                                <Link href={r.isLatest ? page.url : `${page.url}?oldid=${r.id}`} className="stock-history-date">
                                    {date(r.createdAt)}
                                </Link>
                                <StockUser member={r.member} />
                                <span className="stock-history-size">{stockBytes(r.size)}</span>
                                <span className={`stock-size-diff ${diff.tone} ${diff.strong ? 'strong' : ''}`}>{diff.text}</span>
                                {r.summary && <span className="stock-comment">({r.summary})</span>}
                                {stock.canEdit && !r.isLatest && (
                                    <span className="stock-history-links">
                                        (<Link href={`${page.url}?action=edit&oldid=${r.id}`}>この版に戻す</Link>)
                                    </span>
                                )}
                            </li>
                        );
                    })}
                </ul>
            </form>
        </StockShell>
    );
}

StockHistory.layout = () => StockLayout;
