import { Head, Link, usePage } from '@inertiajs/react';
import { StockLayout, StockShell } from '@/components/priv8-stock-shell';
import type { StockShared } from './types';
import type { PageProps } from '@/types';

interface GroupPagesProps {
    stock: StockShared;
    groups: {
        id: number;
        name: string;
        groupUrl: string;
        title: string | null;
        url: string | null;
        exists: boolean;
    }[];
}

/**
 * priv8: 特別:グループのページ（priv8-stock-group-pages）。グループができると、グループと同じ名前のページが予約される。
 * まだ書かれていないものは赤リンク（押すとそのページの編集）、書かれたものは青リンク。
 */
export default function StockGroupPages() {
    const { stock, groups } = usePage<PageProps & GroupPagesProps>().props;
    const written = groups.filter((g) => g.exists).length;

    return (
        <StockShell stock={stock} tab={null} heading='グループのページ'>
            <Head title='グループのページ' />
            <p>
                グループと同じ名前のページは、そのグループのために取ってあります（ほかのページをその名前にはできません）。誰でも書けます。グループの名前が変わると、ページも新しい名前へ移ります。
            </p>
            <p className='stock-search-info'>
                グループ {groups.length} 件のうち、書かれたページ {written} 件
            </p>
            <ul className='stock-group-pages'>
                {groups.map((g) => (
                    <li key={g.id} className={g.url ? undefined : 'is-invalid'}>
                        {g.url ? (
                            <Link
                                href={g.url}
                                className={g.exists ? undefined : 'new'}
                            >
                                {g.title}
                            </Link>
                        ) : (
                            <span title='ページ名に使えない字を含むため、ページはありません'>
                                {g.name}
                            </span>
                        )}{' '}
                        （<Link href={g.groupUrl}>#{g.name}</Link>）
                    </li>
                ))}
            </ul>
        </StockShell>
    );
}

StockGroupPages.layout = () => StockLayout;
