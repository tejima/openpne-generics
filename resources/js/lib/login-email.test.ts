import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loginEmailFromQuery } from './login-email.ts';

test('takes the address the link names', () => {
    assert.equal(loginEmailFromQuery('?email=sns%40example.com'), 'sns@example.com');
    assert.equal(loginEmailFromQuery('?email=sns@example.com&x=1'), 'sns@example.com');
});

test('leaves the field empty for anything else', () => {
    assert.equal(loginEmailFromQuery(''), '');
    assert.equal(loginEmailFromQuery('?email='), '');
    assert.equal(loginEmailFromQuery('?email=not-an-address'), '');
    assert.equal(loginEmailFromQuery('?email=a@b.c&email=d@e.f'), '');
});
