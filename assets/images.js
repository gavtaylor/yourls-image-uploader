(() => {
    'use strict';

    const page = document.getElementById('image-uploader');
    const drop = document.getElementById('iu-drop');
    const file = document.getElementById('iu-file');
    const shorten = document.getElementById('iu-shorten');
    const messages = document.getElementById('iu-messages');
    const heading = document.getElementById('iu-heading');
    const count = document.getElementById('iu-count');
    const empty = document.getElementById('iu-empty');
    const list = document.getElementById('iu-list');
    const dialog = document.getElementById('iu-dialog');
    const dialogImage = document.getElementById('iu-dialog-image');
    const dialogText = document.getElementById('iu-dialog-text');
    const dialogDelete = document.getElementById('iu-dialog-delete');

    let queue = Promise.resolve();
    let deleting = null;

    // Messages -------------------------------------------------------------

    function setMessage(element, text, kind) {
        element.className = 'iu-message' + (kind ? ' iu-' + kind : '');
        element.textContent = text;
    }

    function addMessage(text, kind) {
        const element = document.createElement('p');
        setMessage(element, text, kind);
        messages.append(element);
        if (kind === 'error') {
            element.scrollIntoView({ block: 'nearest' }); // the button may be far down the list
        }
        return element;
    }

    // Starting something new clears what the last action said, but not work in progress.
    function clearMessages() {
        messages.querySelectorAll('.iu-done, .iu-error').forEach((element) => element.remove());
    }

    // Requests -------------------------------------------------------------

    async function send(action, fields) {
        const body = new FormData();
        body.append('do', action);
        body.append('nonce', page.dataset['nonce' + action[0].toUpperCase() + action.slice(1)]);
        Object.entries(fields).forEach(([name, value]) => body.append(name, value));

        let response;
        try {
            response = await fetch(location.pathname + '?page=images', { method: 'POST', body });
        } catch {
            throw new Error('The server could not be reached. Check your connection and try again.');
        }
        if (response.status === 413) {
            throw new Error(page.dataset.tooBig);
        }

        let data;
        try {
            data = await response.json();
        } catch {
            // YOURLS answers with its login page once the login has run out.
            throw new Error(response.ok
                ? 'You have been logged out. Reload the page to log in again.'
                : 'Something went wrong on the server. Try again.');
        }
        if (!response.ok || data.error) {
            throw new Error(data.error || 'Something went wrong on the server. Try again.');
        }
        return data;
    }

    // Uploading ------------------------------------------------------------

    function upload(image) {
        const label = image.name || 'Image';
        const message = addMessage(label + ': waiting…');
        const fields = { image, shorten: shorten.checked ? '1' : '' };

        queue = queue.then(async () => {
            if (image.size > Number(page.dataset.maxBytes)) {
                setMessage(message, label + ': ' + page.dataset.tooBig, 'error');
                return;
            }
            setMessage(message, label + ': uploading…');
            try {
                const data = await send('upload', fields);
                list.insertAdjacentHTML('afterbegin', data.html);
                changeCount(1);
                setMessage(message, label + ': uploaded.' + (data.warning ? ' ' + data.warning : ''), data.warning ? 'error' : 'done');
            } catch (error) {
                setMessage(message, label + ': ' + error.message, 'error');
            }
        });
    }

    function uploadAll(files, nothing) {
        clearMessages();
        if (!files.length) {
            addMessage(nothing, 'error');
        }
        [...files].forEach(upload);
    }

    file.addEventListener('change', () => {
        const files = [...file.files];
        file.value = ''; // so the same file can be chosen again
        if (files.length) {
            uploadAll(files);
        }
    });

    document.addEventListener('paste', (event) => {
        if (dialog.open) {
            return;
        }
        event.preventDefault();
        uploadAll(event.clipboardData.files, 'There is no image on the clipboard.');
    });

    // Listen on the whole window: a drop that misses the box would otherwise open the
    // image in place of the page.
    let dragDepth = 0;
    window.addEventListener('dragenter', () => {
        dragDepth++;
        drop.classList.add('iu-over');
    });
    window.addEventListener('dragleave', () => {
        dragDepth = Math.max(0, dragDepth - 1);
        drop.classList.toggle('iu-over', dragDepth > 0);
    });
    window.addEventListener('dragover', (event) => event.preventDefault());
    window.addEventListener('drop', (event) => {
        event.preventDefault();
        dragDepth = 0;
        drop.classList.remove('iu-over');
        if (!dialog.open) {
            uploadAll(event.dataTransfer.files, 'That was not an image file. Save the image first, or copy and paste it.');
        }
    });

    // The list -------------------------------------------------------------

    function changeCount(by) {
        const total = Number(count.textContent) + by;
        count.textContent = total;
        empty.hidden = total > 0;
    }

    async function copyText(input) {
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
        const input = button.parentElement.querySelector('input');
        const text = button.firstChild; // the visible word, not the hidden description after it
        clearMessages();
        if (await copyText(input)) {
            button.focus();
            text.data = 'Copied';
            setTimeout(() => { text.data = 'Copy'; }, 2000);
            addMessage('Copied ' + input.value, 'done');
        } else {
            addMessage('Could not copy. The address is selected, so you can copy it yourself.', 'error');
        }
    }

    async function createLink(card, button) {
        button.disabled = true;
        clearMessages();
        try {
            const data = await send('link', { name: card.dataset.name });
            card.insertAdjacentHTML('afterend', data.html);
            const updated = card.nextElementSibling;
            card.remove();
            updated.querySelector('[data-short]').nextElementSibling.focus();
            addMessage('Short link created.', 'done');
        } catch (error) {
            button.disabled = false;
            button.focus();
            addMessage(error.message, 'error');
        }
    }

    function askToDelete(card) {
        const links = [...card.querySelectorAll('[data-short]')].map((input) => input.value);
        deleting = card;
        dialogImage.src = card.dataset.url;
        dialogText.textContent = 'Links to it will stop working, and it can\'t be undone.'
            + (links.length ? ' This also deletes ' + links.join(' and ') + '.' : '');
        dialog.showModal();
    }

    document.getElementById('iu-dialog-cancel').addEventListener('click', () => dialog.close());

    dialogDelete.addEventListener('click', async () => {
        const card = deleting;
        dialogDelete.disabled = true;
        clearMessages();
        try {
            await send('delete', { name: card.dataset.name });
            dialog.close();
            card.remove();
            changeCount(-1);
            heading.focus(); // the button that had focus has gone
            addMessage('Image deleted.', 'done');
        } catch (error) {
            dialog.close();
            addMessage(error.message, 'error');
        }
        dialogDelete.disabled = false;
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
        const card = button.closest('.iu-card');
        if (button.dataset.do === 'copy') {
            copy(button);
        } else if (button.dataset.do === 'link') {
            createLink(card, button);
        } else {
            askToDelete(card);
        }
    });
})();
