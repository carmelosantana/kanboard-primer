import assert from 'node:assert/strict';
import { test } from 'node:test';
import { lineDiff } from '../../Assets/js/diff.js';

test('inserts a line between matching lines', () => {
    assert.deepEqual(lineDiff('one\nthree', 'one\ntwo\nthree'), [
        { op: 'same', text: 'one' },
        { op: 'add', text: 'two' },
        { op: 'same', text: 'three' },
    ]);
});

test('deletes a line between matching lines', () => {
    assert.deepEqual(lineDiff('one\ntwo\nthree', 'one\nthree'), [
        { op: 'same', text: 'one' },
        { op: 'del', text: 'two' },
        { op: 'same', text: 'three' },
    ]);
});

test('replaces a line with a deletion followed by an insertion', () => {
    assert.deepEqual(lineDiff('one\nold', 'one\nnew'), [
        { op: 'same', text: 'one' },
        { op: 'del', text: 'old' },
        { op: 'add', text: 'new' },
    ]);
});

test('keeps the longest ordered match when lines move or repeat', () => {
    assert.deepEqual(lineDiff('one\ntwo\none\nthree', 'two\nthree\none'), [
        { op: 'del', text: 'one' },
        { op: 'same', text: 'two' },
        { op: 'del', text: 'one' },
        { op: 'same', text: 'three' },
        { op: 'add', text: 'one' },
    ]);
});

test('compares empty documents and preserves blank lines', () => {
    assert.deepEqual(lineDiff('', ''), []);
    assert.deepEqual(lineDiff('', 'one\r\n\r\ntwo'), [
        { op: 'add', text: 'one' },
        { op: 'add', text: '' },
        { op: 'add', text: 'two' },
    ]);
});
