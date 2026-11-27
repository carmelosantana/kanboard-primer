import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

test('the editor loads the complete preview document as srcdoc', async () => {
    const html = '<!doctype html><html class="theme-dark"><head><style>p { color: white }</style></head><body><p>Draft</p></body></html>';
    const preview = {};
    const status = {};
    const form = {
        elements: { body: { value: 'Draft', addEventListener() {} } },
        dataset: { previewUrl: '/primer/preview', projectId: '1', previewToken: 'token' },
        querySelector(selector) {
            return { '[data-primer-preview]': preview, '[data-primer-preview-status]': status }[selector];
        },
        addEventListener() {},
    };
    let render;
    runInNewContext(readFileSync(new URL('../../Assets/js/editor.js', import.meta.url), 'utf8'), {
        document: { querySelectorAll: () => [form] },
        window: { matchMedia: () => ({ matches: true }) },
        AbortController,
        URLSearchParams,
        clearTimeout() {},
        setTimeout(callback) { render = callback; },
        fetch: async () => ({ ok: true, text: async () => html }),
    });
    await render();
    assert.equal(preview.srcdoc, html);
});
