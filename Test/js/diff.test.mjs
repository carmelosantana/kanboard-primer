import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DIFF_MAX_CELLS, lineDiff } from '../../Assets/js/diff.js';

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

function repeatedLines(text, count) {
    return Array(count).fill(text).join('\n');
}

test('compares revisions just under the cell limit', () => {
    const diff = lineDiff(repeatedLines('old', 1_999), repeatedLines('new', 2_001));
    assert.equal(diff.length, 4_000);
    assert.deepEqual(diff[1_998], { op: 'del', text: 'old' });
    assert.deepEqual(diff[1_999], { op: 'add', text: 'new' });
    assert.equal(DIFF_MAX_CELLS, 4_000_000);
});

test('skips an oversized comparison in well under a second', () => {
    const before = repeatedLines('old', 2_000);
    const after = repeatedLines('new', 2_001);
    const start = performance.now();
    const diff = lineDiff(before, after);
    const elapsed = performance.now() - start;
    assert.ok(diff === null, 'oversized comparisons should return null');
    assert.ok(elapsed < 500, `oversized comparison took ${elapsed} ms`);
});

test('trims large common prefixes and suffixes before applying the limit', () => {
    const prefix = repeatedLines('prefix', 20_000) + '\n';
    const suffix = '\n' + repeatedLines('suffix', 20_000);
    const diff = lineDiff(prefix + 'old' + suffix, prefix + 'new' + suffix);
    assert.equal(diff.length, 40_002);
    assert.deepEqual(diff.slice(19_999, 20_003), [
        { op: 'same', text: 'prefix' },
        { op: 'del', text: 'old' },
        { op: 'add', text: 'new' },
        { op: 'same', text: 'suffix' },
    ]);
});
