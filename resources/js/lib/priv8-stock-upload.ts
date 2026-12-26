import { xsrfHeader } from '@/lib/csrf';

/** priv8: Stock の画像を上げる（見たまま編集・ソースの編集の貼り付け・ドラッグ・選ぶ）。質問はしない（2026-12-15） */
export interface StockUploaded {
    name: string;
    url: string;
    width: number | null;
    height: number | null;
}

export async function uploadStockImage(file: File): Promise<StockUploaded | { error: string }> {
    const body = new FormData();
    body.append('file', file);
    try {
        const response = await fetch('/stock-api/upload', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', ...xsrfHeader() }, body });
        if (response.ok) return (await response.json()) as StockUploaded;
        const err = (await response.json().catch(() => null)) as { message?: string; errors?: Record<string, string[]> } | null;
        return { error: err?.errors?.file?.[0] ?? err?.message ?? '画像を上げられませんでした。' };
    } catch {
        return { error: '画像を上げられませんでした。' };
    }
}
