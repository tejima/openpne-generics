import { useCallback, useEffect, useState } from 'react';

/** priv8: ナビの「グループ」の下の一覧を畳んだかどうか。この端末に覚えておく */
const KEY = 'priv8.nav.groupsOpen';

export function useFoldedRooms(): [boolean, () => void] {
    const [open, setOpen] = useState(true);
    useEffect(() => {
        try {
            if (window.localStorage.getItem(KEY) === '0') {
                setOpen(false);
            }
        } catch {
            // 覚えられない端末では、いつも開いておく
        }
    }, []);
    const toggle = useCallback(() => {
        setOpen((now) => {
            try {
                window.localStorage.setItem(KEY, now ? '0' : '1');
            } catch {
                // 同上
            }
            return !now;
        });
    }, []);

    return [open, toggle];
}
