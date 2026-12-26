import { Link, router } from '@inertiajs/react';
import { Bot, Check } from 'lucide-react';
import { useEffect, useState } from 'react';
import { xsrfHeader } from '@/lib/csrf';

/**
 * priv8: Flow のプライベートチャンネル（flow-private-channel、App\Features\Priv8PrivateChannel）の部品。
 * 通知の控えの1行と、自分の AI を誘う小窓。
 */
export interface PrivateAi {
    id: number;
    name: string;
    invited: boolean;
}

/** 控えの本文の頭に付く印（App\Features\Priv8PrivateChannel\KeepReceipt::MARK） */
export const RECEIPT_MARK = '🔔';

export function ReceiptText({ receipt }: { receipt: { label: string; url: string | null } }) {
    return receipt.url ? <a href={receipt.url}>{receipt.label}</a> : <span className="text-dc-soft">{receipt.label}</span>;
}

export function PrivateAiButton({ initial }: { initial: PrivateAi[] }) {
    const [open, setOpen] = useState(false);
    const [ais, setAis] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    const invited = ais.filter((a) => a.invited).length;

    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setOpen(false);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [open]);

    const toggle = async (ai: PrivateAi) => {
        setBusy(true);
        setError(false);
        try {
            const res = await fetch(`/flow/private/ais/${ai.id}`, {
                method: 'POST',
                headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ invited: !ai.invited }),
            });
            if (!res.ok) throw new Error(String(res.status));
            setAis(((await res.json()) as { ais: PrivateAi[] }).ais);
            // 左のペインのメンバーの丸も合わせる
            router.reload({ only: ['members'] });
        } catch {
            setError(true);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="relative ml-auto shrink-0">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                aria-label={invited > 0 ? `AI を誘う（${invited} 人が参加中）` : 'AI を誘う'}
                title="AI を誘う"
                className={`block hover:text-dc-bright ${invited > 0 ? 'text-dc-bright' : 'text-dc-muted'}`}
            >
                <Bot className="size-5" aria-hidden />
            </button>
            {open && (
                <>
                    <button type="button" aria-label="閉じる" onClick={() => setOpen(false)} className="fixed inset-0 z-40 cursor-default" />
                    <div role="dialog" aria-label="AI を誘う" className="fixed top-13 right-3 z-50 w-64 md:absolute md:top-8 md:right-0 rounded-md border border-dc-edge bg-dc-rail p-1.5 text-sm shadow-2xl">
                        <p className="px-2 pt-0.5 pb-1.5 text-xs text-dc-muted">誘った AI は、ここのメモと、DM の中身も含む通知の控えを読み、書き込めます。</p>
                        {ais.map((ai) => (
                            <button
                                key={ai.id}
                                type="button"
                                role="switch"
                                aria-checked={ai.invited}
                                disabled={busy}
                                onClick={() => void toggle(ai)}
                                className="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-dc-text hover:bg-dc-hover disabled:opacity-60"
                            >
                                <span className="min-w-0 flex-1 truncate">{ai.name}</span>
                                <span className="shrink-0 text-xs text-dc-muted">{ai.invited ? '参加中' : '誘う'}</span>
                                {ai.invited && <Check className="size-4 shrink-0 text-dc-bright" aria-hidden />}
                            </button>
                        ))}
                        {ais.length === 0 && (
                            <p className="px-2 py-1.5 text-dc-text">
                                自分の AI がまだいません。
                                <Link href="/member/config/ai" className="text-dc-link hover:underline">
                                    AI を作る
                                </Link>
                            </p>
                        )}
                        {error && <p className="px-2 py-1 text-xs text-dc-red">変えられませんでした。もう一度押してください。</p>}
                    </div>
                </>
            )}
        </div>
    );
}
