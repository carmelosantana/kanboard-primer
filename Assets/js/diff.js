export const DIFF_MAX_CELLS = 4_000_000;
export const DIFF_MAX_LINES = 20_000;

export function lineDiff(a, b) {
    const before = a === '' ? [] : a.split(/\r\n|\n|\r/);
    const after = b === '' ? [] : b.split(/\r\n|\n|\r/);
    if (before.length + after.length > DIFF_MAX_LINES) {
        return null;
    }

    let start = 0;
    let endBefore = before.length;
    let endAfter = after.length;

    while (start < endBefore && start < endAfter && before[start] === after[start]) {
        start++;
    }
    while (endBefore > start && endAfter > start && before[endBefore - 1] === after[endAfter - 1]) {
        endBefore--;
        endAfter--;
    }

    const rows = endBefore - start;
    const columns = endAfter - start;
    const stride = columns + 1;
    const cells = (rows + 1) * stride;
    if (cells > DIFF_MAX_CELLS) {
        return null;
    }

    // Use one buffer so narrow comparisons do not allocate an array per line.
    let lengths;
    if (rows > 0 && columns > 0) {
        lengths = new Uint32Array(cells);
        for (let i = rows - 1; i >= 0; i--) {
            for (let j = columns - 1; j >= 0; j--) {
                const cell = i * stride + j;
                lengths[cell] = before[start + i] === after[start + j]
                    ? 1 + lengths[cell + stride + 1]
                    : Math.max(lengths[cell + stride], lengths[cell + 1]);
            }
        }
    }

    const diff = [];
    for (let k = 0; k < start; k++) {
        diff.push({ op: 'same', text: before[k] });
    }
    let i = 0;
    let j = 0;
    while (i < rows || j < columns) {
        if (i < rows && j < columns && before[start + i] === after[start + j]) {
            diff.push({ op: 'same', text: before[start + i] });
            i++;
            j++;
        } else if (i < rows && (j === columns || lengths[(i + 1) * stride + j] >= lengths[i * stride + j + 1])) {
            diff.push({ op: 'del', text: before[start + i++] });
        } else {
            diff.push({ op: 'add', text: after[start + j++] });
        }
    }
    for (let k = endBefore; k < before.length; k++) {
        diff.push({ op: 'same', text: before[k] });
    }

    return diff;
}

function renderDiff(container) {
    const before = container.querySelector('[data-primer-before]').value;
    const after = container.querySelector('[data-primer-after]').value;
    const diff = lineDiff(before, after);
    const table = container.querySelector('table');
    if (diff === null) {
        container.querySelector('[data-primer-raw-from]').textContent = before;
        container.querySelector('[data-primer-raw-to]').textContent = after;
        table.hidden = true;
        container.querySelector('[data-primer-diff-fallback]').hidden = false;
        return;
    }

    const rows = table.querySelector('tbody');
    const deleted = [];
    const added = [];

    function addRow(left, right) {
        const row = rows.insertRow();
        for (const text of [left, right]) {
            const line = document.createElement('pre');
            line.textContent = text ?? '';
            row.insertCell().append(line);
        }
    }

    function flushChanges() {
        for (let i = 0; i < Math.max(deleted.length, added.length); i++) {
            addRow(deleted[i], added[i]);
        }
        deleted.length = 0;
        added.length = 0;
    }

    for (const { op, text } of diff) {
        if (op === 'same') {
            flushChanges();
            addRow('  ' + text, '  ' + text);
        } else if (op === 'del') {
            deleted.push('- ' + text);
        } else {
            added.push('+ ' + text);
        }
    }
    flushChanges();
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-primer-diff]').forEach(renderDiff);
}
