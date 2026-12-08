// File fields (components/ui/file-input): the chosen file's name, or how many, next to the button.
document.querySelectorAll('[data-file-input]').forEach((box) => {
    const input = box.querySelector('input[type="file"]');
    const name = box.querySelector('[data-file-name]');
    if (!input || !name) {
        return;
    }
    input.addEventListener('change', () => {
        const files = input.files ? [...input.files] : [];
        if (files.length === 0) {
            name.textContent = name.dataset.none;
        } else if (files.length === 1) {
            name.textContent = files[0].name;
        } else {
            name.textContent = name.dataset.many.replace(':count', String(files.length));
        }
        box.classList.toggle('has-file', files.length > 0);
    });
});

// Files sent as soon as they are chosen (input data-auto-upload): the send button goes, the chosen
// files are listed with their sizes while the browser uploads them, then the page comes back with
// them in the documents list (where each can be deleted).
const size = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} kB`);

document.querySelectorAll('input[type="file"][data-auto-upload]').forEach((input) => {
    const form = input.form;
    if (!form) {
        return;
    }
    const fallback = form.querySelector('[data-upload-fallback]');
    const list = form.querySelector('[data-upload-list]');
    if (fallback) {
        fallback.hidden = true;
    }
    input.addEventListener('change', () => {
        const files = input.files ? [...input.files] : [];
        if (files.length === 0 || form.dataset.sending === '1') {
            return;
        }
        if (list) {
            // One line says it is uploading, then one row per file: the name shortened inside the box
            // (its extension always shown, the whole name on hover), the size at the end.
            const head = document.createElement('li');
            head.className = 'a-upload-head';
            head.textContent = input.dataset.uploading || '';
            list.replaceChildren(head, ...files.map((file) => {
                const dot = file.name.lastIndexOf('.');
                const cut = dot > 0 && file.name.length - dot <= 8 ? dot : file.name.length;
                const item = document.createElement('li');
                item.title = file.name;
                const name = document.createElement('span');
                name.className = 'a-upload-name';
                const stem = document.createElement('span');
                stem.className = 'a-upload-stem';
                stem.textContent = file.name.slice(0, cut);
                const extension = document.createElement('span');
                extension.textContent = file.name.slice(cut);
                name.append(stem, extension);
                const weight = document.createElement('span');
                weight.className = 'a-upload-size';
                weight.textContent = size(file.size);
                item.append(name, weight);
                return item;
            }));
            list.hidden = false;
        }
        form.dataset.sending = '1';
        form.setAttribute('aria-busy', 'true');
        form.requestSubmit();
        // After the form took its values: nothing else can be chosen or changed while it sends.
        form.querySelectorAll('select, label.a-btn').forEach((control) => {
            control.setAttribute('aria-disabled', 'true');
            control.classList.add('is-sending');
        });
        const chosen = form.querySelector('[data-file-name]');
        if (chosen) {
            chosen.hidden = true;
        }
    });
});
