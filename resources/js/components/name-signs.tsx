import { usePageProps } from '@/components/group-tag-text';

/**
 * priv8: 名前の後ろに出す、入っているグループの絵文字（name-signs、App\Features\Priv8MemberNames）。名前が長くて切れるときも
 * 絵文字は残る。設定 PRIV8_NAME_SIGNS がオフなら表が空なので、何も出ない。Flow などのアプリは、名前そのものに付いてくるので使わない。
 * 並びの隙間を詰めて、名前のすぐ後ろに置く（2026-12-19）
 */
export function NameSigns({ id }: { id: number | undefined }) {
    const signs = usePageProps()?.priv8NameSigns?.[id ?? 0];
    if (!signs?.length) {
        return null;
    }
    const label = signs.map((s) => s.name).join('、');

    return (
        <span role="img" aria-label={label} title={label} className="-ml-1.5 shrink-0 leading-none">
            {signs.map((s) => s.emoji).join('')}
        </span>
    );
}
