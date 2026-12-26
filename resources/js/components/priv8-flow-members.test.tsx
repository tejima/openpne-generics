import { describe, expect, it } from 'vitest';
import { staggerRows } from '@/lib/priv8-basic-page';
import { faceRowSizes } from './priv8-flow-members';

describe('Flow の左のペインのメンバーの丸の並び（priv8-flow-left-pane）', () => {
    const ids = (n: number) => Array.from({ length: n }, (_, i) => i + 1);

    it('広い画面は 5・4・5・4', () => {
        expect(staggerRows(ids(20), faceRowSizes(true)).map((r) => r.length)).toEqual([5, 4, 5, 4, 2]);
    });

    it('狭い画面は 4・3・4・3', () => {
        expect(staggerRows(ids(20), faceRowSizes(false)).map((r) => r.length)).toEqual([4, 3, 4, 3, 4, 2]);
    });

    it('先頭はログイン中の人のまま（並べ替えない）', () => {
        expect(staggerRows([7, 1, 2], faceRowSizes(true))[0]).toEqual([7, 1, 2]);
    });
});
