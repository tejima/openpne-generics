import assert from 'node:assert/strict';
import { test } from 'node:test';
import { insertKitUrl, kitInsertUrl } from './priv8-kit-insert.ts';

const URL_ = 'https://sns.test/forms/3';

test('空の欄には URL と空白だけを入れる', () => {
    assert.deepEqual(insertKitUrl('', 0, URL_), { value: `${URL_} `, caret: URL_.length + 1 });
});

test('文のあとには行を分けて入れる', () => {
    assert.equal(insertKitUrl('答えてね', 4, URL_).value, `答えてね\n${URL_} `);
    assert.equal(insertKitUrl('答えてね\n', 5, URL_).value, `答えてね\n${URL_} `);
});

test('文の途中に入れても、前後の文は残り、カーソルは続きの頭に来る', () => {
    const { value, caret } = insertKitUrl('前後', 1, URL_);
    assert.equal(value, `前\n${URL_}\n後`);
    assert.equal(value.slice(caret), '後');
    assert.equal(insertKitUrl('前\n後', 1, URL_).value, `前\n${URL_}\n後`);
});

test('Stock の題の括弧はエンコードする', () => {
    assert.equal(kitInsertUrl('/stock/A_(b)', 'https://sns.test'), 'https://sns.test/stock/A_%28b%29');
});
