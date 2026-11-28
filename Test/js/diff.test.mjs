import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as diffModule from '../../Assets/js/diff.js';

const { DIFF_MAX_CELLS, DIFF_MAX_LINES, lineDiff } = diffModule;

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
    const diff = lineDiff(repeatedLines('old', 1_998), repeatedLines('new', 2_000));
    assert.equal(diff.length, 3_998);
    assert.deepEqual(diff[1_997], { op: 'del', text: 'old' });
    assert.deepEqual(diff[1_998], { op: 'add', text: 'new' });
    assert.equal(DIFF_MAX_CELLS, 4_000_000);
});

test('compares revisions exactly at the cell limit', () => {
    const diff = lineDiff(repeatedLines('old', 1_999), repeatedLines('new', 1_999));
    assert.ok(diff !== null, 'a comparison of exactly DIFF_MAX_CELLS cells should diff');
    assert.equal(diff.length, 3_998);
});

test('skips an oversized comparison in well under a second', () => {
    const before = repeatedLines('old', 1_999);
    const after = repeatedLines('new', 2_001);
    const start = performance.now();
    const diff = lineDiff(before, after);
    const elapsed = performance.now() - start;
    assert.ok(diff === null, 'oversized comparisons should return null');
    assert.ok(elapsed < 500, `oversized comparison took ${elapsed} ms`);
});

test('skips a skewed comparison above the total line limit', () => {
    assert.ok(lineDiff('old', repeatedLines('new', 100_000)) === null);
});

test('compares revisions at the total line limit', () => {
    const revision = repeatedLines('same', 10_000);
    assert.equal(lineDiff(revision, revision).length, 10_000);
    assert.equal(DIFF_MAX_LINES, 20_000);
});

test('counts shared lines toward the total line limit', () => {
    const revision = repeatedLines('same', 10_000);
    assert.ok(lineDiff(revision, revision + '\nnew') === null);
});

test('trims large common prefixes and suffixes before applying the cell limit', () => {
    const prefix = repeatedLines('prefix', 4_000) + '\n';
    const suffix = '\n' + repeatedLines('suffix', 4_000);
    const diff = lineDiff(prefix + 'old' + suffix, prefix + 'new' + suffix);
    assert.equal(diff.length, 8_002);
    assert.deepEqual(diff.slice(3_999, 4_003), [
        { op: 'same', text: 'prefix' },
        { op: 'del', text: 'old' },
        { op: 'add', text: 'new' },
        { op: 'same', text: 'suffix' },
    ]);
});
