import assert from 'node:assert/strict';
import test from 'node:test';
import { priv8Wording, withPriv8Wording } from './priv8-wording.ts';

test('talk becomes flow but a token stays a token', () => {
    assert.deepEqual(priv8Wording({ Talk: 'トーク', a: 'アクセストークン', b: '%community%のトークに投稿' }), {
        Talk: 'Flow',
        a: 'アクセストークン',
        b: '%community%のFlowに投稿',
    });
});

test('only the Japanese dictionary is reworded', () => {
    const files = withPriv8Wording({ '/lang/ja.json': { default: { Talk: 'トーク' } }, '/lang/en.json': { default: { Talk: 'Talk' } } });
    assert.equal((files['/lang/ja.json'] as unknown as Record<string, string>).Talk, 'Flow');
    assert.equal(files['/lang/en.json'].default.Talk, 'Talk');
});
