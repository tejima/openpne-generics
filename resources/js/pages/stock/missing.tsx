import { Head, Link, usePage } from '@inertiajs/react';
import { StockLayout, StockShell } from '@/components/priv8-stock-shell';
import { stockUrl } from '@/lib/priv8-stock-format';
import type { StockMissingProps } from './types';
import type { PageProps } from '@/types';

/** priv8: まだ無いページ・読めないページ・使えないページ名（MediaWiki の「この名前の項目はありません」）。 */
export default function StockMissing() {
    const { stock, title, reason, page } = usePage<PageProps & StockMissingProps>().props;
    const url = page?.url ?? stockUrl(title);

    return (
        <StockShell stock={stock} page={reason === 'none' ? page : undefined} heading={title}>
            <Head title={title} />
            <div className="stock-notice">
                {reason === 'none' && stock.publicListUrl === url && <p>いま外部に公開しているページはありません。ページのいちばん下の「外部に公開する」を押すと、ここに載ります。</p>}
                {reason === 'none' && stock.publicListUrl !== url && (
                    <>
                        <p>
                            <b>この Stock には現在この名前のページはありません。</b>
                        </p>
                        <ul>
                            {stock.canEdit ? (
                                <li>
                                    <Link href={`${url}?action=edit&redlink=1`}>「{title}」を新規作成する</Link>
                                </li>
                            ) : (
                                <li>
                                    ページを作るには <a href="/login">ログイン</a> してください。
                                </li>
                            )}
                            <li>
                                <Link href={`${stockUrl('特別:検索')}?search=${encodeURIComponent(title)}&fulltext=1`}>ほかのページで「{title}」を検索する</Link>
                            </li>
                        </ul>
                    </>
                )}
                {reason === 'login' && (
                    <p>
                        このページは SNS の参加者だけが読めます。<a href="/login">ログイン</a>してください。
                    </p>
                )}
                {reason === 'invalid' && <p>このページ名は使えません（# &lt; &gt; [ ] | {'{ }'} は使えません）。</p>}
                {reason === 'revision' && (
                    <p>
                        指定した版は見つかりませんでした。<Link href={url}>最新版</Link>を見てください。
                    </p>
                )}
                {reason === 'special' && <p>そのような特別ページはありません。</p>}
            </div>
        </StockShell>
    );
}

StockMissing.layout = () => StockLayout;
