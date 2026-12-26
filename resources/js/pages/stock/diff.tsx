import { Head, Link, usePage } from '@inertiajs/react';
import { StockContent, StockLayout, StockShell, StockUser, useStockDate } from '@/components/priv8-stock-shell';
import type { StockDiffProps, StockRevisionRef } from './types';
import type { PageProps } from '@/types';

/** priv8: 2つの版の差分（?diff=…&oldid=…）。MediaWiki と同じく左に古い版、右に新しい版、下に新しい版の本文。 */
export default function StockDiffView() {
    const date = useStockDate();
    const { stock, page, old, new: next, rows, html } = usePage<PageProps & StockDiffProps>().props;

    return (
        <StockShell stock={stock} page={page} tab={null} heading={<>「{page.title}」の版間の差分</>}>
            <Head title={`「${page.title}」の版間の差分`} />
            <table className="stock-diff">
                <colgroup>
                    <col className="diff-marker" />
                    <col className="diff-content" />
                    <col className="diff-marker" />
                    <col className="diff-content" />
                </colgroup>
                <thead>
                    <tr>
                        <td colSpan={2} className="diff-otitle">
                            {old ? (
                                <RevisionTitle url={page.url} revision={old} label="版" />
                            ) : (
                                <span>（最初の版）</span>
                            )}
                            {old?.previousId && (
                                <div>
                                    <Link href={`${page.url}?diff=prev&oldid=${old.id}`}>← 前の差分</Link>
                                </div>
                            )}
                        </td>
                        <td colSpan={2} className="diff-ntitle">
                            <RevisionTitle url={page.url} revision={next} label={next.isLatest ? '最新版' : '版'} latest={next.isLatest} />
                            {stock.canEdit && !next.isLatest && (
                                <div>
                                    <Link href={`${page.url}?action=edit&oldid=${next.id}`}>この版に戻す</Link>
                                </div>
                            )}
                            {next.nextId && (
                                <div>
                                    <Link href={`${page.url}?diff=next&oldid=${next.id}`}>次の差分 →</Link>
                                </div>
                            )}
                        </td>
                    </tr>
                </thead>
                <tbody>
                    {rows.length === 0 && (
                        <tr>
                            <td colSpan={4} className="diff-notice">
                                （相違点なし）
                            </td>
                        </tr>
                    )}
                    {rows.map((row, i) =>
                        row.type === 'header' ? (
                            <tr key={i}>
                                <td colSpan={2} className="diff-lineno">
                                    {row.left} 行目:
                                </td>
                                <td colSpan={2} className="diff-lineno">
                                    {row.right} 行目:
                                </td>
                            </tr>
                        ) : (
                            <tr key={i}>
                                {row.type === 'add' ? (
                                    <td colSpan={2} className="diff-empty" />
                                ) : (
                                    <>
                                        <td className="diff-marker" data-marker={row.type === 'context' ? '' : '−'} />
                                        <td
                                            className={row.type === 'context' ? 'diff-context' : 'diff-deletedline'}
                                            dangerouslySetInnerHTML={{ __html: row.left ?? '' }}
                                        />
                                    </>
                                )}
                                {row.type === 'del' ? (
                                    <td colSpan={2} className="diff-empty" />
                                ) : (
                                    <>
                                        <td className="diff-marker" data-marker={row.type === 'context' ? '' : '+'} />
                                        <td
                                            className={row.type === 'context' ? 'diff-context' : 'diff-addedline'}
                                            dangerouslySetInnerHTML={{ __html: row.right ?? '' }}
                                        />
                                    </>
                                )}
                            </tr>
                        ),
                    )}
                </tbody>
            </table>
            <h2 className="stock-diff-current-version">{next.isLatest ? '最新版' : `${date(next.createdAt)}時点における版`}</h2>
            <StockContent html={html} />
        </StockShell>
    );
}

function RevisionTitle({ url, revision, label, latest = false }: { url: string; revision: StockRevisionRef; label: string; latest?: boolean }) {
    const date = useStockDate();
    return (
        <>
            <div>
                <strong>
                    <Link href={latest ? url : `${url}?oldid=${revision.id}`}>
                        {label === '最新版' ? `最新版 (${date(revision.createdAt)})` : `${date(revision.createdAt)}時点における版`}
                    </Link>
                </strong>
            </div>
            <div>
                <StockUser member={revision.member} />
            </div>
            <div className="stock-comment">{revision.summary ? `(${revision.summary})` : ' '}</div>
        </>
    );
}

StockDiffView.layout = () => StockLayout;
