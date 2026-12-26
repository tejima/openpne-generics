import { useEffect } from "react";

/** パネルに保存していない書きかけがあるかを、地図の画面に伝える（パネルが閉じたら「ない」に戻す）。 */
export function useDirty(
    dirty: boolean,
    onDirty: (dirty: boolean) => void,
): void {
    useEffect(() => {
        onDirty(dirty);
        return () => onDirty(false);
    }, [dirty, onDirty]);
}
