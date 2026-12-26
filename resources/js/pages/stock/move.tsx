import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { StockLayout, StockShell } from '@/components/priv8-stock-shell';
import type { StockShared } from './types';
import type { PageProps } from '@/types';

interface MoveProps {
    stock: StockShared;
    from: string;
    fromUrl: string;
}

/** priv8: 特別:移動/ページ名（MediaWiki の MovePage。2026-12-20 提案 2）。旧名には転送ページを残すのが決まり */
export default function StockMove() {
    const { stock, from, fromUrl } = usePage<PageProps & MoveProps>().props;
    const form = useForm({ from, to: from, reason: '', leaveRedirect: true });

    return (
        <StockShell stock={stock} tab={null} heading={<>「{from}」を移動</>}>
            <Head title={`「${from}」を移動`} />
            <p>
                ページの名前を変えます。履歴は新しい名前に付いていきます。Stock の中のリンクは自動では張り替えないので、移したあと「
                <Link href={`/stock/特別:リンク元/${encodeURIComponent(from)}`}>リンク元</Link>」で一覧を見て直してください。
            </p>
            <form
                className="flex max-w-xl flex-col gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/stock-api/move');
                }}
            >
                <p>
                    元の名前: <Link href={fromUrl}>{from}</Link>
                </p>
                <label>
                    新しい名前{' '}
                    <input type="text" value={form.data.to} onChange={(e) => form.setData('to', e.target.value)} required autoFocus />
                </label>
                {form.errors.to && <p className="text-destructive">{form.errors.to}</p>}
                <label>
                    理由{' '}
                    <input type="text" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} placeholder="（なくてもよい）" />
                </label>
                <label>
                    <input type="checkbox" checked={form.data.leaveRedirect} onChange={(e) => form.setData('leaveRedirect', e.target.checked)} /> 元の名前に転送ページを残す（外から張られたリンクのため、残すのが決まりです）
                </label>
                <p>
                    <button type="submit" className="stock-button primary" disabled={form.processing || form.data.to.trim() === '' || form.data.to === from}>
                        ページを移動
                    </button>
                </p>
            </form>
        </StockShell>
    );
}

StockMove.layout = () => StockLayout;
