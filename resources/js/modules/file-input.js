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
            list.replaceChildren(...files.map((file) => {
                const item = document.createElement('li');
                const name = document.createElement('span');
                name.className = 'a-upload-name';
                name.textContent = file.name;
                const state = document.createElement('span');
                state.className = 'a-upload-state';
                state.textContent = `${size(file.size)} · ${input.dataset.uploading || ''}`;
                item.append(name, state);
                return item;
            }));
            list.hidden = false;
        }
        form.dataset.sending = '1';
        form.setAttribute('aria-busy', 'true');
        form.requestSubmit();
    });
});
