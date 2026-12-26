import { usePage } from '@inertiajs/react';
import type { PageProps } from '@/types';

/**
 * priv8: ログインページの画像（manager-image、App\Features\Priv8Manager\Site\PictureChanges）。画面いっぱいに敷き、
 * 名前と下のリンクには地の色の板を敷いて読めるようにする（resources/css/priv8-login.css）。画像が無ければ何も出さない。
 */
export function Priv8LoginPicture() {
    const { priv8LoginPicture: url } = usePage<PageProps>().props;
    if (!url) return null;

    return <img src={url} alt="" className="priv8-login-picture fixed inset-0 -z-10 size-full object-cover" />;
}
