import { Link } from '@inertiajs/react';
import { BrandMark } from '@/components/brand-mark';

/**
 * priv8: ストック・フローは SNS にあとから付けた専用の機能で、画面も SNS に揃えない（2026-12-04）。
 * ただし SNS のアイコンは必ず出し、押すと SNS のトップ（/）に戻る。
 */
export function Priv8SnsHome({ className = '' }: { className?: string }) {
    return (
        <Link href="/" title="SNS のトップへ" aria-label="SNS のトップへ" className={`shrink-0 rounded-md transition hover:opacity-80 ${className}`}>
            <BrandMark size="sm" />
        </Link>
    );
}
