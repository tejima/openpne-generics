import { describe, expect, it } from 'vitest';
import data from '@/data/priv8-reaction-emoji.json';
import { normalizeQuery, searchEmoji, type EmojiGroup } from './priv8-flow-emoji-picker';

const groups = (data as unknown as { groups: EmojiGroup[] }).groups;
const first = (q: string) => searchEmoji(groups, q)[0]?.[0];

describe('Flow の絵文字の一覧の検索（priv8-flow-emoji-picker）', () => {
    it('カタカナとひらがな、大文字と小文字を同じに読む', () => {
        expect(normalizeQuery('スマイル Heart')).toBe('すまいる heart');
    });

    it('日本語の名前・検索語、英語の名前・ショートコードで探せる', () => {
        expect(first('ピザ')).toBe('🍕');
        expect(first('pizza')).toBe('🍕');
        expect(searchEmoji(groups, 'ねこ').map((r) => r[0])).toContain('🐈');
        expect(searchEmoji(groups, '爆笑').map((r) => r[0])).toContain('😂');
        expect(first('thumbsup')).toBe('👍');
    });

    it('語をいくつか書くと、全部に当たるものだけ', () => {
        const hits = searchEmoji(groups, 'heart red').map((r) => r[0]);
        expect(hits).toContain('❤️');
        expect(hits).not.toContain('💙');
    });

    it('上流の決まった8個も一覧に入っている', () => {
        const all = new Set(groups.flatMap((g) => g.emoji.map((r) => r[0])));
        for (const e of ['👍', '❤️', '😂', '😮', '😢', '🙏', '🎉', '✅']) expect(all.has(e)).toBe(true);
    });

    it('当たらなければ空', () => {
        expect(searchEmoji(groups, 'zzzzqqq')).toEqual([]);
        expect(searchEmoji(groups, '  ')).toEqual([]);
    });
});
