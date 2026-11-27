export function lineDiff(a, b) {
    const before = a === '' ? [] : a.split(/\r\n|\n|\r/);
    const after = b === '' ? [] : b.split(/\r\n|\n|\r/);
    const diff = [];
    let start = 0;
    let endBefore = before.length;
    let endAfter = after.length;

    while (start < endBefore && start < endAfter && before[start] === after[start]) {
        diff.push({ op: 'same', text: before[start++] });
    }
    while (endBefore > start && endAfter > start && before[endBefore - 1] === after[endAfter - 1]) {
        endBefore--;
        endAfter--;
    }

    const rows = endBefore - start;
    const columns = endAfter - start;
    const lengths = Array.from({ length: rows + 1 }, () => new Uint32Array(columns + 1));
    for (let i = rows - 1; i >= 0; i--) {
        for (let j = columns - 1; j >= 0; j--) {
            lengths[i][j] = before[start + i] === after[start + j]
                ? 1 + lengths[i + 1][j + 1]
                : Math.max(lengths[i + 1][j], lengths[i][j + 1]);
        }
    }

    let i = 0;
    let j = 0;
    while (i < rows || j < columns) {
        if (i < rows && j < columns && before[start + i] === after[start + j]) {
            diff.push({ op: 'same', text: before[start + i] });
            i++;
            j++;
        } else if (i < rows && (j === columns || lengths[i + 1][j] >= lengths[i][j + 1])) {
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
    const table = container.querySelector('tbody');
    const deleted = [];
    const added = [];

    function addRow(left, right) {
        const row = table.insertRow();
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

    for (const { op, text } of lineDiff(before, after)) {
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
