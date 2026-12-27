import { Head, Link, usePage } from '@inertiajs/react';
import { StockLayout, StockShell, useStockDate } from '@/components/priv8-stock-shell';
import { stockBytes, stockUrl } from '@/lib/priv8-stock-format';
import type { StockSearchProps } from './types';
import type { PageProps } from '@/types';

/** priv8: 特別:検索（?search=語）。題がそのままあればサーバーがそのページへ送るので、ここは結果の一覧。 */
export default function StockSearch() {
    const date = useStockDate();
    const { stock, query, results, createTitle } = usePage<PageProps & StockSearchProps>().props;

    return (
        <StockShell stock={stock} tab={null} heading="検索結果">
            <Head title={query ? `「${query}」の検索結果` : '検索'} />
            <form className="stock-search-page" action={stockUrl('特別:検索')} method="get">
                <input type="search" name="search" defaultValue={query} aria-label="検索する語" autoFocus={!query} />
                <input type="hidden" name="fulltext" value="1" />
                <button type="submit" className="stock-button primary">
                    検索
                </button>
            </form>
            {createTitle && stock.canEdit && (
                <p className="stock-search-create">
                    この Stock でページ「
                    <Link href={`${stockUrl(createTitle)}?action=edit&redlink=1`} className="new">
                        {createTitle}
                    </Link>
                    」を新規作成しましょう！
                </p>
            )}
            {query && results.length === 0 && <p className="stock-search-none">一致するものはありませんでした。</p>}
            {results.length > 0 && <p className="stock-search-info">{results.length} 件の結果</p>}
            <ul className="stock-search-results">
                {results.map((r) => (
                    <li key={r.title}>
                        <div className="stock-search-title">
                            <Link href={r.url}>{r.title}</Link>
                            {stock.canEdit && r.scope === 'public' && <span className="stock-public-mark">外部に公開中</span>}
                        </div>
                        <div className="stock-search-snippet" dangerouslySetInnerHTML={{ __html: r.snippet }} />
                        <div className="stock-search-meta">
                            {stockBytes(r.size)} - {date(r.updatedAt)}
                        </div>
                    </li>
                ))}
            </ul>
        </StockShell>
    );
}

StockSearch.layout = () => StockLayout;
