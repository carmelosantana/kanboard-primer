function startEditor(form) {
    const body = form.elements.body;
    const preview = form.querySelector('[data-primer-preview]');
    const previewStatus = form.querySelector('[data-primer-preview-status]');
    const suggestions = form.querySelector('[data-primer-suggestions]');
    const previewPolicy = "default-src 'none'; style-src 'unsafe-inline'; img-src data:";
    let pending;
    let timer;
    let titles;
    let suggestionVersion = 0;

    function schedulePreview() {
        pending?.abort();
        clearTimeout(timer);
        const request = new AbortController();
        pending = request;
        timer = setTimeout(async () => {
            try {
                const response = await fetch(form.dataset.previewUrl, {
                    method: 'POST',
                    body: new URLSearchParams({
                        body: body.value,
                        project_id: form.dataset.projectId,
                        csrf_token: form.dataset.previewToken,
                    }),
                    signal: request.signal,
                });
                if (!response.ok || response.redirected) {
                    throw new Error('Preview request failed');
                }
                const html = await response.text();
                if (!request.signal.aborted) {
                    preview.srcdoc = '<!doctype html><meta charset="utf-8">'
                        + '<meta http-equiv="Content-Security-Policy" content="' + previewPolicy + '">' + html;
                    previewStatus.textContent = '';
                }
            } catch {
                if (!request.signal.aborted) {
                    previewStatus.textContent = form.dataset.previewError;
                }
            }
        }, 250);
    }

    function clearSuggestions() {
        suggestionVersion++;
        suggestions.hidden = true;
        suggestions.replaceChildren();
    }

    async function showSuggestions() {
        clearSuggestions();
        const end = body.selectionStart;
        const match = body.value.slice(0, end).match(/\[\[([^\[\]\r\n]*)$/);
        if (!match || end !== body.selectionEnd) {
            return;
        }
        const version = suggestionVersion;
        titles ??= fetch(form.dataset.titlesUrl).then(response => {
            if (!response.ok) {
                throw new Error('Title request failed');
            }
            return response.json();
        }).catch(() => {
            titles = undefined;
            return [];
        });

        const query = match[1].toLowerCase();
        const items = (await titles).filter(title => title.toLowerCase().includes(query)).slice(0, 8);
        if (version !== suggestionVersion || document.activeElement !== body || end !== body.selectionStart) {
            return;
        }
        for (const title of items) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn';
            button.textContent = title;
            button.addEventListener('click', () => {
                const close = body.value.slice(end).match(/^[^\[\]\r\n]*\]\]/);
                body.setRangeText('[[' + title + ']]', end - match[0].length, end + (close?.[0].length ?? 0), 'end');
                clearSuggestions();
                body.focus();
                schedulePreview();
            });
            suggestions.append(button);
        }
        suggestions.hidden = items.length === 0;
    }

    body.addEventListener('input', () => {
        schedulePreview();
        showSuggestions();
    });
    body.addEventListener('click', clearSuggestions);
    body.addEventListener('keyup', event => {
        if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
            showSuggestions();
        }
    });
    form.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !suggestions.hidden) {
            clearSuggestions();
            body.focus();
        }
    });
    form.addEventListener('focusout', event => {
        if (event.relatedTarget !== body && !suggestions.contains(event.relatedTarget)) {
            clearSuggestions();
        }
    });

    const add = form.querySelector('[data-primer-add-attachment]');
    if (add) {
        const rows = form.querySelector('[data-primer-attachment-rows]');
        const template = form.querySelector('[data-primer-attachment-template]');
        add.hidden = false;
        add.addEventListener('click', () => {
            const row = template.content.cloneNode(true);
            const select = row.querySelector('select');
            for (const field of row.querySelectorAll('[name]')) {
                field.name = field.name.replace('INDEX', rows.childElementCount);
            }
            rows.append(row);
            select.focus();
        });
    }

    schedulePreview();
}

for (const form of document.querySelectorAll('[data-primer-editor]')) {
    startEditor(form);
}
