import { Head, Link, usePage } from '@inertiajs/react';
import { StockLayout, StockShell } from '@/components/priv8-stock-shell';
import { stockUrl } from '@/lib/priv8-stock-format';
import type { StockShared } from './types';
import type { PageProps } from '@/types';

interface LinksHereProps {
    stock: StockShared;
    target: string;
    targetUrl: string | null;
    results: { title: string; url: string }[];
}

/** priv8: 特別:リンク元/ページ名（MediaWiki の WhatLinksHere）。そのページへリンクしている・テンプレートを貼っているページの一覧（2026-12-20） */
export default function StockLinksHere() {
    const { stock, target, targetUrl, results } = usePage<PageProps & LinksHereProps>().props;

    return (
        <StockShell stock={stock} tab={null} heading="リンク元">
            <Head title={target ? `「${target}」のリンク元` : 'リンク元'} />
            <form className="stock-search-page" action={stockUrl('特別:リンク元')} method="get">
                <input type="search" name="target" defaultValue={target} aria-label="ページ名" autoFocus={!target} />
                <button type="submit" className="stock-button primary">
                    表示
                </button>
            </form>
            {target && targetUrl && (
                <p className="stock-search-info">
                    <Link href={targetUrl}>{target}</Link> へリンクしているページ：{results.length} 件
                </p>
            )}
            {target && results.length === 0 && <p className="stock-search-none">このページにリンクしているページはありません。</p>}
            <ul>
                {results.map((r) => (
                    <li key={r.title}>
                        <Link href={r.url}>{r.title}</Link>
                    </li>
                ))}
            </ul>
        </StockShell>
    );
}

StockLinksHere.layout = () => StockLayout;
