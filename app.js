'use strict';

const THEME_KEY = 'todo-theme';

const themeToggle = document.getElementById('theme-toggle');
const installBtn = document.getElementById('install-btn');
const netStatus = document.getElementById('net-status');
const statusRegion = document.getElementById('status');

function announce(message) {
    if (!statusRegion) return;
    statusRegion.textContent = '';
    window.setTimeout(function () { statusRegion.textContent = message; }, 50);
}

// ---------- Tema ----------
function applyTheme(isDark) {
    document.body.classList.toggle('dark-mode', isDark);
    if (themeToggle) themeToggle.textContent = isDark ? 'Light Mode' : 'Dark Mode';
}

function loadTheme() {
    let saved = null;
    try { saved = localStorage.getItem(THEME_KEY); } catch (error) { saved = null; }

    if (saved === 'dark' || saved === 'light') {
        applyTheme(saved === 'dark');
        return;
    }
    applyTheme(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
}

if (themeToggle) {
    themeToggle.addEventListener('click', function () {
        const isDark = !document.body.classList.contains('dark-mode');
        applyTheme(isDark);
        try { localStorage.setItem(THEME_KEY, isDark ? 'dark' : 'light'); } catch (error) {}
    });
}

// ---------- REST API client (E06) ----------
const csrfMeta = document.querySelector('meta[name="csrf-token"]');
const csrfToken = csrfMeta ? csrfMeta.content : '';
const FLASH_KEY = 'todo-flash';
const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

class ApiError extends Error {
    constructor(status, code, message, fields) {
        super(message);
        this.status = status;
        this.code = code;
        this.fields = fields || {};
    }
}

async function apiRequest(method, path, body) {
    const options = {
        method: method,
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrfToken }
    };

    if (body instanceof FormData) {
        options.body = body;
    } else if (body !== undefined) {
        options.headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(body);
    }

    let response;
    try {
        response = await fetch('api/' + path, options);
    } catch (error) {
        throw new ApiError(0, 'offline', 'Tidak bisa menghubungi server. Cek koneksi internet kamu.');
    }

    let payload = null;
    if (response.status !== 204) {
        try { payload = await response.json(); } catch (error) { payload = null; }
    }

    if (!response.ok) {
        const info = (payload && payload.error) || {};
        throw new ApiError(response.status, info.code || 'error', info.message || 'Permintaan gagal.', payload && payload.errors);
    }

    return payload;
}

function showFlash(type, message) {
    const main = document.getElementById('main-content');
    if (!main) return;

    let box = document.getElementById('js-flash');
    if (!box) {
        box = document.createElement('div');
        box.id = 'js-flash';
        main.insertBefore(box, main.firstChild);
    }

    box.className = 'flash flash-' + (type === 'error' ? 'error' : 'success');
    box.setAttribute('role', type === 'error' ? 'alert' : 'status');
    box.textContent = message;
}

function queueFlash(type, message) {
    try { sessionStorage.setItem(FLASH_KEY, JSON.stringify({ type: type, message: message })); } catch (error) {}
}

function showQueuedFlash() {
    let raw = null;
    try {
        raw = sessionStorage.getItem(FLASH_KEY);
        sessionStorage.removeItem(FLASH_KEY);
    } catch (error) { raw = null; }

    if (!raw) return;

    try {
        const flash = JSON.parse(raw);
        showFlash(flash.type, flash.message);
    } catch (error) {}
}

// Centang selesai -> PATCH /api/tasks/{id}
document.querySelectorAll('.js-toggle').forEach(function (checkbox) {
    checkbox.addEventListener('change', async function () {
        const form = checkbox.form;
        const id = form.querySelector('input[name="id"]').value;
        const wanted = checkbox.checked;

        checkbox.disabled = true;
        try {
            await apiRequest('PATCH', 'tasks/' + id, { is_done: wanted });
            queueFlash('success', wanted ? 'Task marked as done.' : 'Task marked as not done.');
            window.location.reload();
        } catch (error) {
            checkbox.checked = !wanted;
            checkbox.disabled = false;
            showFlash('error', error.message);
        }
    });
});

// Hapus -> konfirmasi, lalu DELETE /api/tasks/{id}
document.querySelectorAll('form.js-confirm').forEach(function (form) {
    form.addEventListener('submit', async function (event) {
        event.preventDefault();

        if (!window.confirm(form.dataset.confirm || 'Yakin?')) return;

        const id = form.querySelector('input[name="id"]').value;
        const page = form.querySelector('input[name="page"]').value;
        const button = form.querySelector('button[type="submit"]');

        button.disabled = true;
        try {
            await apiRequest('DELETE', 'tasks/' + id);
            queueFlash('success', 'Task was deleted.');
            window.location.href = 'index.php?page=' + encodeURIComponent(page);
        } catch (error) {
            button.disabled = false;
            showFlash('error', error.message);
        }
    });
});

// Form tambah / edit -> POST /api/tasks atau PUT /api/tasks/{id} (+ endpoint /image untuk gambar)
const taskForm = document.getElementById('task-form');
const formErrors = document.getElementById('form-errors');

function showFormErrors(messages) {
    if (!formErrors) return;

    formErrors.textContent = '';
    const list = document.createElement('ul');
    messages.forEach(function (message) {
        const item = document.createElement('li');
        item.textContent = message;
        list.appendChild(item);
    });
    formErrors.appendChild(list);
    formErrors.hidden = false;
    formErrors.focus();
}

if (taskForm) {
    taskForm.addEventListener('submit', async function (event) {
        event.preventDefault();

        const isUpdate = taskForm.dataset.mode === 'update';
        const taskId = taskForm.dataset.taskId;
        const fileInput = taskForm.querySelector('#image');
        const file = fileInput && fileInput.files.length > 0 ? fileInput.files[0] : null;
        const removeImage = taskForm.querySelector('#remove_image');
        const submitButton = taskForm.querySelector('button[type="submit"]');

        if (formErrors) formErrors.hidden = true;

        if (file && file.size > MAX_IMAGE_BYTES) {
            showFormErrors(['Image is too large (maximum 2 MB).']);
            return;
        }
        if (file && IMAGE_TYPES.indexOf(file.type) === -1) {
            showFormErrors(['Image must be a JPG, PNG, WEBP, or GIF file.']);
            return;
        }

        const payload = {
            title: taskForm.querySelector('#title').value,
            tag: taskForm.querySelector('#tag').value,
            deadline: taskForm.querySelector('#deadline').value || null,
            description: taskForm.querySelector('#description').value,
            is_shared: taskForm.querySelector('#is_shared').checked
        };

        submitButton.disabled = true;
        try {
            const result = isUpdate
                ? await apiRequest('PUT', 'tasks/' + taskId, payload)
                : await apiRequest('POST', 'tasks', payload);
            const task = result.data;

            let imageProblem = null;
            try {
                if (file) {
                    const upload = new FormData();
                    upload.append('image', file);
                    await apiRequest('POST', 'tasks/' + task.id + '/image', upload);
                } else if (removeImage && removeImage.checked && task.image) {
                    await apiRequest('DELETE', 'tasks/' + task.id + '/image');
                }
            } catch (error) {
                imageProblem = error.message;
            }

            if (imageProblem) {
                queueFlash('error', 'Task "' + task.title + '" was saved, but the image failed: ' + imageProblem);
            } else {
                queueFlash('success', 'Task "' + task.title + '" was ' + (isUpdate ? 'updated.' : 'added.'));
            }

            window.location.href = 'index.php?page=' + (task.is_shared ? 'shared' : 'personal') + '&id=' + task.id;
        } catch (error) {
            const fieldMessages = Object.keys(error.fields).map(function (key) { return error.fields[key]; });
            showFormErrors(fieldMessages.length > 0 ? fieldMessages : [error.message]);
            submitButton.disabled = false;
        }
    });
}

// ---------- Online / offline ----------
function updateNetworkStatus() {
    if (!netStatus) return;
    const offline = !navigator.onLine;
    netStatus.hidden = !offline;
    document.body.classList.toggle('is-offline', offline);
    if (offline) announce('Kamu sedang offline. Menampilkan data yang tersimpan.');
}

window.addEventListener('online', function () {
    updateNetworkStatus();
    announce('Koneksi kembali online.');
});
window.addEventListener('offline', updateNetworkStatus);

// ---------- Service Worker ----------
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('sw.js').catch(function (error) {
            console.warn('Service Worker gagal didaftarkan:', error);
        });
    });
}

// ---------- Tombol Install ----------
let deferredPrompt = null;

window.addEventListener('beforeinstallprompt', function (event) {
    event.preventDefault();
    deferredPrompt = event;
    if (installBtn) installBtn.hidden = false;
});

if (installBtn) {
    installBtn.addEventListener('click', async function () {
        if (!deferredPrompt) return;
        deferredPrompt.prompt();
        const choice = await deferredPrompt.userChoice;
        announce(choice.outcome === 'accepted' ? 'Aplikasi sedang di-install.' : 'Install dibatalkan.');
        deferredPrompt = null;
        installBtn.hidden = true;
    });
}

window.addEventListener('appinstalled', function () {
    deferredPrompt = null;
    if (installBtn) installBtn.hidden = true;
    announce('Aplikasi berhasil di-install.');
});

loadTheme();
updateNetworkStatus();
showQueuedFlash();
