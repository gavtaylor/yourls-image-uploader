(() => {
    'use strict';

    const page = document.getElementById('gavtaylor-iu');
    const drop = document.getElementById('gavtaylor-iu-drop');
    const file = document.getElementById('gavtaylor-iu-file');
    const shorten = document.getElementById('gavtaylor-iu-shorten');
    const messages = document.getElementById('gavtaylor-iu-messages');
    const heading = document.getElementById('gavtaylor-iu-heading');
    const count = document.getElementById('gavtaylor-iu-count');
    const empty = document.getElementById('gavtaylor-iu-empty');
    const list = document.getElementById('gavtaylor-iu-list');
    const dialog = document.getElementById('gavtaylor-iu-dialog');
    const dialog_image = document.getElementById('gavtaylor-iu-dialog-image');
    const dialog_text = document.getElementById('gavtaylor-iu-dialog-text');
    const dialog_delete = document.getElementById('gavtaylor-iu-dialog-delete');

    const text = JSON.parse(page.dataset.text);
    let queue = Promise.resolve();
    let deleting = null;

    // Messages -------------------------------------------------------------

    function set_message(element, message, kind) {
        element.className = 'gavtaylor-iu-message' + (kind ? ' gavtaylor-iu-' + kind : '');
        element.textContent = message;
    }

    function add_message(message, kind) {
        const element = document.createElement('p');
        set_message(element, message, kind);
        messages.append(element);
        if (kind === 'error') {
            element.scrollIntoView({ block: 'nearest' }); // the button may be far down the list
        }
        return element;
    }

    // Starting something new clears what the last action said, but not work in progress.
    function clear_messages() {
        messages.querySelectorAll('.gavtaylor-iu-done, .gavtaylor-iu-error').forEach((element) => element.remove());
    }

    // Requests -------------------------------------------------------------

    async function send(action, fields) {
        const body = new FormData();
        body.append('do', action);
        body.append('nonce', page.dataset['nonce' + action[0].toUpperCase() + action.slice(1)]);
        Object.entries(fields).forEach(([name, value]) => body.append(name, value));

        let response;
        try {
            response = await fetch(page.dataset.url, { method: 'POST', body });
        } catch {
            throw new Error(text.offline);
        }
        if (response.status === 413) {
            throw new Error(text.too_big);
        }

        let data;
        try {
            data = await response.json();
        } catch {
            // YOURLS answers with its login page once the login has run out.
            throw new Error(response.ok
                ? text.logged_out
                : text.failed);
        }
        if (!response.ok || data.error) {
            throw new Error(data.error || text.failed);
        }
        return data;
    }

    // Uploading ------------------------------------------------------------

    function upload(image) {
        const label = image.name || text.image;
        const message = add_message(label + ': ' + text.waiting);
        const fields = { image, shorten: shorten.checked ? '1' : '' };

        queue = queue.then(async () => {
            if (image.size > Number(page.dataset.maxBytes)) {
                set_message(message, label + ': ' + text.too_big, 'error');
                return;
            }
            set_message(message, label + ': ' + text.uploading);
            try {
                const data = await send('upload', fields);
                list.insertAdjacentHTML('afterbegin', data.html);
                change_count(1);
                set_message(message, label + ': ' + text.uploaded + (data.warning ? ' ' + data.warning : ''), data.warning ? 'error' : 'done');
            } catch (error) {
                set_message(message, label + ': ' + error.message, 'error');
            }
        });
    }

    function upload_all(files, nothing) {
        clear_messages();
        if (!files.length) {
            add_message(nothing, 'error');
        }
        [...files].forEach(upload);
    }

    file.addEventListener('change', () => {
        const files = [...file.files];
        file.value = ''; // so the same file can be chosen again
        if (files.length) {
            upload_all(files);
        }
    });

    document.addEventListener('paste', (event) => {
        if (dialog.open) {
            return;
        }
        event.preventDefault();
        upload_all(event.clipboardData.files, text.empty_paste);
    });

    // Listen on the whole window: a drop that misses the box would otherwise open the
    // image in place of the page.
    let drag_depth = 0;
    window.addEventListener('dragenter', () => {
        drag_depth++;
        drop.classList.add('gavtaylor-iu-over');
    });
    window.addEventListener('dragleave', () => {
        drag_depth = Math.max(0, drag_depth - 1);
        drop.classList.toggle('gavtaylor-iu-over', drag_depth > 0);
    });
    window.addEventListener('dragover', (event) => event.preventDefault());
    window.addEventListener('drop', (event) => {
        event.preventDefault();
        drag_depth = 0;
        drop.classList.remove('gavtaylor-iu-over');
        if (!dialog.open) {
            upload_all(event.dataTransfer.files, text.empty_drop);
        }
    });

    // The list -------------------------------------------------------------

    function change_count(by) {
        const total = Number(count.textContent) + by;
        count.textContent = total;
        empty.hidden = total > 0;
    }

    async function copy_text(input) {
        try {
            await navigator.clipboard.writeText(input.value);
            return true;
        } catch {
            // Browsers offer the clipboard only over https; this older way needs no such thing.
            input.select();
            return document.execCommand('copy');
        }
    }

    async function copy(button) {
        const input = [...button.closest('.gavtaylor-iu-card').querySelectorAll('input')]
            .find((element) => element.value === button.value);
        const word = button.firstChild; // the visible word, not the hidden description after it
        clear_messages();
        if (await copy_text(input)) {
            button.focus();
            button.dataset.label ??= word.data;
            word.data = text.copied;
            setTimeout(() => { word.data = button.dataset.label; }, 2000);
            add_message(text.copied + ' ' + input.value, 'done');
        } else {
            add_message(text.copy_failed, 'error');
        }
    }

    async function create_link(card, button) {
        button.disabled = true;
        clear_messages();
        try {
            const data = await send('link', { name: card.dataset.name });
            card.insertAdjacentHTML('afterend', data.html);
            const updated = card.nextElementSibling;
            card.remove();
            [...updated.querySelectorAll('[data-do=copy]')].pop().focus();
            add_message(text.link_created, 'done');
        } catch (error) {
            button.disabled = false;
            button.focus();
            add_message(error.message, 'error');
        }
    }

    function ask_to_delete(card) {
        const links = [...card.querySelectorAll('[data-short]')].map((input) => input.value);
        deleting = card;
        dialog_image.src = card.dataset.url;
        dialog_text.textContent = text.delete_text
            + (links.length ? ' ' + text.delete_links + ' ' + links.join(', ') : '');
        dialog.showModal();
    }

    document.getElementById('gavtaylor-iu-dialog-cancel').addEventListener('click', () => dialog.close());

    dialog_delete.addEventListener('click', async () => {
        const card = deleting;
        dialog_delete.disabled = true;
        clear_messages();
        try {
            await send('delete', { name: card.dataset.name });
            dialog.close();
            card.remove();
            change_count(-1);
            heading.focus(); // the button that had focus has gone
            add_message(text.deleted, 'done');
        } catch (error) {
            dialog.close();
            add_message(error.message, 'error');
        }
        dialog_delete.disabled = false;
    });

    list.addEventListener('click', (event) => {
        if (event.target.matches('input')) {
            event.target.select();
            return;
        }
        const button = event.target.closest('[data-do]');
        if (!button) {
            return;
        }
        const card = button.closest('.gavtaylor-iu-card');
        if (button.dataset.do === 'copy') {
            copy(button);
        } else if (button.dataset.do === 'link') {
            create_link(card, button);
        } else {
            ask_to_delete(card);
        }
    });
})();
