import {
    CHUNK_SIZE,
    ChunkRequestError,
    parseErrorResponse,
    runChunkedRequest,
} from './import-chunk-runner.js';

const uploadZone = document.getElementById('uploadZone');
const fileInput = document.getElementById('fileInput');
const uploadProgress = document.getElementById('uploadProgress');
const uploadForm = document.getElementById('uploadForm');
const resumeChunkBtn = document.getElementById('resumeChunkBtn');

let pendingResumeState = null;

if (resumeChunkBtn) {
    resumeChunkBtn.addEventListener('click', () => {
        if (!pendingResumeState) return;
        const { tempPath, offset, limit, totalRows, allErrors } = pendingResumeState;
        pendingResumeState = null;
        document.getElementById('genericErrorModal').style.display = 'none';
        document.getElementById('progressModal').style.display = 'flex';
        startValidationFrom(tempPath, offset, limit, totalRows, allErrors);
    });
}

if (uploadZone && fileInput) {
    ['dragenter', 'dragover'].forEach(e => {
        uploadZone.addEventListener(e, ev => { ev.preventDefault(); uploadZone.classList.add('dragover'); });
    });
    ['dragleave', 'drop'].forEach(e => {
        uploadZone.addEventListener(e, ev => { ev.preventDefault(); uploadZone.classList.remove('dragover'); });
    });
    uploadZone.addEventListener('drop', e => {
        const file = e.dataTransfer.files[0];
        if (file) {
            const dt = new DataTransfer();
            dt.items.add(file);
            fileInput.files = dt.files;
            showFile(file);
        }
    });

    fileInput.addEventListener('change', function() {
        if (this.files[0]) showFile(this.files[0]);
    });
}

function showFile(file) {
    document.getElementById('fileName').textContent = file.name;
    document.getElementById('fileSize').textContent = formatSize(file.size);
    uploadProgress.classList.add('show');
    uploadZone.style.display = 'none';
}

function clearFile() {
    fileInput.value = '';
    pendingResumeState = null;
    uploadProgress.classList.remove('show');
    uploadZone.style.display = '';
}

function formatSize(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / 1048576).toFixed(1) + ' MB';
}

if (uploadForm) {
    uploadForm.addEventListener('submit', function(e) {
        e.preventDefault();

        const file = fileInput.files[0];
        if (!file) return;

        pendingResumeState = null;

        const progressModal = document.getElementById('progressModal');
        const progressTitle = document.getElementById('progressTitle');
        const progressStatus = document.getElementById('progressStatus');
        const progressBar = document.getElementById('progressBar');
        const progressPercent = document.getElementById('progressPercent');

        progressModal.style.display = 'flex';
        progressTitle.textContent = 'Memvalidasi Data...';
        progressStatus.textContent = 'Mengunggah & mengekstrak berkas di server...';
        progressBar.style.width = '0%';
        progressPercent.textContent = '0%';

        const maxSize = 10 * 1024 * 1024;
        if (file.size > maxSize) {
            progressModal.style.display = 'none';
            showGenericError(`Ukuran file terlalu besar (${formatSize(file.size)}). Maksimal ukuran file adalah 10 MB.`, false);
            return;
        }

        const formData = new FormData();
        formData.append('file', file);
        formData.append('_token', window.InputConfig.csrfToken);

        fetch(window.InputConfig.uploadRoute, {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
            },
        })
        .then(response => {
            if (!response.ok) {
                if (response.status === 413) {
                    throw new ChunkRequestError(
                        'Ukuran file terlalu besar (Content Too Large). Konfigurasi server PHP (post_max_size / upload_max_filesize) Anda menolak file ini.',
                        { status: 413, retryable: false }
                    );
                }
                return parseErrorResponse(response, 'saat mengunggah berkas');
            }
            return response.json();
        })
        .then(data => {
            if (!data || !data.success) {
                throw new ChunkRequestError((data && data.message) || 'Gagal mengunggah berkas.', { status: 422 });
            }

            const totalRows = data.total_rows;
            const tempPath = data.temp_path;

            if (totalRows <= 0) {
                throw new ChunkRequestError('Berkas Excel tidak memiliki baris data (kosong).', { status: 422 });
            }

            startValidationFrom(tempPath, 2, CHUNK_SIZE, totalRows, []);
        })
        .catch(err => {
            progressModal.style.display = 'none';
            let errMsg = (err && err.message) ? err.message : 'Terjadi kesalahan koneksi saat mengunggah berkas.';
            if (errMsg.includes('Failed to fetch') || errMsg.includes('NetworkError')) {
                errMsg = 'Koneksi terputus. Hal ini biasanya terjadi jika file Excel terlalu besar melebihi batas konfigurasi PHP (post_max_size / upload_max_filesize) atau jaringan server terganggu.';
            }
            showGenericError(errMsg, false);
        });
    });
}

function startValidationFrom(tempPath, offset, limit, totalRows, allErrors) {
    runChunkedRequest({
        route: window.InputConfig.processChunkRoute,
        csrfToken: window.InputConfig.csrfToken,
        tempPath,
        mode: 'validate',
        totalRows,
        offset,
        limit,
        verbActive: 'Memvalidasi',
        verbRetry: 'validasi',
        verbError: 'memvalidasi',
        progressStatus: document.getElementById('progressStatus'),
        progressBar: document.getElementById('progressBar'),
        progressPercent: document.getElementById('progressPercent'),
        onChunkData: data => {
            if (data.errors && data.errors.length > 0) {
                allErrors.push(...data.errors);
            }
        },
        onComplete: () => {
            document.getElementById('progressModal').style.display = 'none';
            if (allErrors.length > 0) {
                renderValidationErrors(allErrors);
            } else {
                window.location.href = window.InputConfig.confirmShowRoute;
            }
        },
        onFail: ({ message, canResume, resumeOffset, limit: chunkLimit }) => {
            document.getElementById('progressModal').style.display = 'none';
            if (canResume) {
                pendingResumeState = { tempPath, offset: resumeOffset, limit: chunkLimit, totalRows, allErrors };
            }
            showGenericError(message, canResume);
        },
    });
}

function escapeHtml(text) {
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function renderValidationErrors(errors) {
    const errorCountText = document.getElementById('errorCountText');
    const errorTableBody = document.getElementById('errorTableBody');

    errorCountText.textContent = `${errors.length} error ditemukan`;
    errorTableBody.innerHTML = '';

    errors.forEach(error => {
        const splitIndex = error.indexOf(': ');
        let lineNum = '';
        let message = error;

        if (splitIndex !== -1 && error.startsWith('Baris')) {
            lineNum = error.substring(0, splitIndex).replace('Baris ', '');
            message = error.substring(splitIndex + 2);
        }

        const isSimilarity = error.includes('Kemungkinan typo') || error.includes('kemiripan');

        const tr = document.createElement('tr');
        if (isSimilarity) tr.style.background = '#fffbeb';

        tr.innerHTML = `
            <td><span class="error-badge" ${isSimilarity ? 'style="background:#fef3c7;color:#b45309"' : ''}>Baris ${escapeHtml(lineNum)}</span></td>
            <td style="color:#374151;line-height:1.5">
                ${isSimilarity ? '<i class="fas fa-exclamation-triangle" style="color:#d97706;margin-right:4px"></i>' : ''}
                ${escapeHtml(message)}
            </td>
        `;
        errorTableBody.appendChild(tr);
    });

    document.getElementById('errorModal').style.display = 'flex';
}

function showGenericError(message, showResume = false) {
    document.getElementById('genericErrorContent').textContent = message;
    if (resumeChunkBtn) {
        resumeChunkBtn.style.display = showResume ? 'inline-flex' : 'none';
    }
    document.getElementById('genericErrorModal').style.display = 'flex';
}

window.clearFile = clearFile;
