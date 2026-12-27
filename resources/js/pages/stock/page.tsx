import { Head, Link, usePage } from '@inertiajs/react';
import { KitTalk } from '@/components/priv8-kit-talk';
import { StockLayout, StockShell, StockUser, useStockDate } from '@/components/priv8-stock-shell';
import { stockBytes, stockUrl } from '@/lib/priv8-stock-format';
import type { StockPageProps } from './types';
import { useVisualEdit } from './visual-edit';
import type { PageProps } from '@/types';

/** priv8: Stock のページの閲覧（/stock/ページ名、?oldid=N で古い版）。 */
export default function StockPageView() {
    const date = useStockDate();
    const { stock, page, html, toc, oldRevision, lastEdited, categories, categoryMembers, file, redirectedFrom, redirectTo } = usePage<PageProps & StockPageProps>().props;
    // 見たまま編集（今の版の、本文のあるページだけ。転送のページ・古い版・画像だけのページと、確かめてから保存する「公開ページの一覧」はソースの編集）
    const visual = useVisualEdit({ page, html, enabled: stock.canEdit && page.exists && !oldRevision && !redirectTo && !page.isPublicList });

    return (
        <StockShell
            stock={stock}
            page={page}
            toc={toc}
            lastEdited={oldRevision ? null : lastEdited}
            toolbar={visual.toolbar}
            onEdit={visual.available ? () => visual.start() : undefined}
            subtitle={
                oldRevision ? (
                  <div className="stock-revision-nav">
                        <p>
                            これは <StockUser member={oldRevision.member} /> による {date(oldRevision.createdAt)} 時点の版です
                            {oldRevision.summary && <span className="stock-comment">（{oldRevision.summary}）</span>}。
                            現在の版とは大きく異なる場合があります。
                        </p>
                        <p>
                            {oldRevision.previousId ? <Link href={`${page.url}?diff=prev&oldid=${oldRevision.id}`}>差分</Link> : '差分'}
                            {' ← '}
                            {oldRevision.previousId ? <Link href={`${page.url}?oldid=${oldRevision.previousId}`}>前の版</Link> : '前の版'}
                            {' | '}
                            <Link href={page.url}>最新版</Link> (<Link href={`${page.url}?diff=cur&oldid=${oldRevision.id}`}>差分</Link>)
                            {' | '}
                            {oldRevision.nextId ? <Link href={`${page.url}?oldid=${oldRevision.nextId}`}>次の版</Link> : '次の版'}
                            {' → '}
                            {oldRevision.nextId ? <Link href={`${page.url}?diff=next&oldid=${oldRevision.id}`}>差分</Link> : '差分'}
                            {stock.canEdit && (
                                <>
                                    {' | '}
                                    <Link href={`${page.url}?action=edit&oldid=${oldRevision.id}`}>この版に戻す</Link>
                                </>
                            )}
                        </p>
                    </div>
                ) : redirectedFrom ? (
                    <span>
                        （<Link href={`${stockUrl(redirectedFrom)}?redirect=no`}>{redirectedFrom}</Link>から転送）
                    </span>
                ) : undefined
            }
        >
            <Head title={page.title} />
            {redirectTo && (
                <div className="stock-redirect">
                    <span className="stock-redirect-label">転送先:</span>
                    <Link href={redirectTo.url}>{redirectTo.title}</Link>
                </div>
            )}
            {file && (
                <div className="stock-file-page">
                    <a href={file.url}>
                        <img src={file.url} alt={file.name} width={file.width ?? undefined} height={file.height ?? undefined} />
                    </a>
                    <p className="stock-file-info">
                        <a href={file.url}>元のファイル</a>（{file.width && file.height ? `${file.width} × ${file.height} ピクセル、` : ''}
                        ファイルサイズ: {stockBytes(file.size)}、MIME タイプ: {file.mime}）
                    </p>
                    {!page.exists && <p className="stock-file-info">このファイルの説明のページはまだありません。</p>}
                </div>
            )}
            {visual.body}
            {categoryMembers && (
                <div className="stock-category-members">
                    <h2>カテゴリ「{page.title.replace(/^[^:]+:/, '')}」にあるページ</h2>
                    <p>このカテゴリには {categoryMembers.length} ページがあります。</p>
                    <ul>
                        {categoryMembers.map((m) => (
                            <li key={m.title}>
                                <Link href={m.url}>{m.title}</Link>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {categories.length > 0 && (
                <div className="stock-catlinks">
                    カテゴリ:
                    <ul>
                        {categories.map((c) => (
                            <li key={c.name}>
                                <Link href={c.exists ? c.url : `${c.url}?action=edit&redlink=1`} className={c.exists ? '' : 'new'}>
                                    {c.name}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {page.exists && !oldRevision && !redirectTo && !visual.editing && <KitTalk href={page.url} className="mt-8 border-t border-border pt-4" />}
        </StockShell>
    );
}

StockPageView.layout = () => StockLayout;
