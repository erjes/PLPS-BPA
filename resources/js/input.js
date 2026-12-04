import {
    CHUNK_SIZE,
    ChunkRequestError,
    isRetryableError,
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

function generateUploadId() {
    const rand = Math.random().toString(36).slice(2, 10) + Math.random().toString(36).slice(2, 10);
    return `upl_${Date.now().toString(36)}_${rand}`.slice(0, 48);
}

async function sendUploadChunkWithRetry(url, formData, csrfToken, chunkLabel, maxAttempts = 3) {
    let lastError;
    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });

            if (!response.ok) {
                if (response.status === 413) {
                    throw new ChunkRequestError(
                        'Ukuran potongan file ditolak oleh server (413 Content Too Large). Periksa batas post_max_size / client_max_body_size server.',
                        { status: 413, retryable: false }
                    );
                }
                if (response.status === 419) {
                    throw new ChunkRequestError(
                        'Sesi halaman telah habis (CSRF Token kedaluwarsa). Silakan muat ulang halaman lalu coba unggah kembali.',
                        { status: 419, retryable: false }
                    );
                }
                await parseErrorResponse(response, `saat mengunggah ${chunkLabel}`);
            }

            return await response.json();
        } catch (err) {
            lastError = err;
            if (!isRetryableError(err) || attempt >= maxAttempts) {
                throw err;
            }
            await new Promise(resolve => setTimeout(resolve, 1000 * attempt));
        }
    }
    throw lastError;
}

async function uploadFileInChunks(file, elements) {
    const config = window.InputConfig || {};
    const chunkSize = Math.max(64 * 1024, Number(config.uploadChunkSizeBytes) || (1024 * 1024));
    const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
    const uploadId = generateUploadId();
    const uploadChunkRoute = config.uploadChunkRoute || config.uploadRoute;

    elements.progressTitle.textContent = 'Mengunggah Berkas...';

    let finalData = null;

    for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex++) {
        const start = chunkIndex * chunkSize;
        const end = Math.min(start + chunkSize, file.size);
        const chunkBlob = file.slice(start, end);
        const chunkLabel = totalChunks > 1
            ? `bagian ${chunkIndex + 1} dari ${totalChunks}`
            : 'berkas';

        const percentBefore = Math.floor((chunkIndex / totalChunks) * 100);
        elements.progressBar.style.width = `${percentBefore}%`;
        elements.progressPercent.textContent = `${percentBefore}%`;
        elements.progressStatus.textContent = totalChunks > 1
            ? `Mengunggah berkas (${chunkLabel})...`
            : 'Mengunggah & mengekstrak berkas di server...';

        const formData = new FormData();
        formData.append('chunk', chunkBlob, `part_${chunkIndex}.bin`);
        formData.append('upload_id', uploadId);
        formData.append('chunk_index', String(chunkIndex));
        formData.append('total_chunks', String(totalChunks));
        formData.append('filename', file.name);
        formData.append('total_size', String(file.size));
        formData.append('_token', config.csrfToken);

        const data = await sendUploadChunkWithRetry(uploadChunkRoute, formData, config.csrfToken, chunkLabel);

        if (!data || !data.success) {
            throw new ChunkRequestError(
                (data && data.message) || 'Gagal mengunggah potongan berkas.',
                { status: 422, retryable: false }
            );
        }

        const percentAfter = Math.floor(((chunkIndex + 1) / totalChunks) * 100);
        elements.progressBar.style.width = `${percentAfter}%`;
        elements.progressPercent.textContent = `${percentAfter}%`;

        if (chunkIndex === totalChunks - 1) {
            finalData = data;
        }
    }

    return finalData;
}

if (uploadForm) {
    uploadForm.addEventListener('submit', async function(e) {
        e.preventDefault();

        const file = fileInput.files[0];
        if (!file) return;

        pendingResumeState = null;

        const config = window.InputConfig || {};
        const maxSize = Number(config.maxFileSizeBytes) || (50 * 1024 * 1024);
        const maxSizeMb = Number(config.maxFileSizeMb) || Math.round(maxSize / (1024 * 1024));

        const progressModal = document.getElementById('progressModal');
        const progressTitle = document.getElementById('progressTitle');
        const progressStatus = document.getElementById('progressStatus');
        const progressBar = document.getElementById('progressBar');
        const progressPercent = document.getElementById('progressPercent');

        const ext = (file.name.split('.').pop() || '').toLowerCase();
        if (ext !== 'xlsx' && ext !== 'csv') {
            showGenericError('Format file tidak didukung. Harus berupa .xlsx atau .csv.', false);
            return;
        }

        if (file.size <= 0) {
            showGenericError('File yang dipilih kosong (0 B).', false);
            return;
        }

        if (file.size > maxSize) {
            showGenericError(`Ukuran file terlalu besar (${formatSize(file.size)}). Maksimal ukuran file adalah ${maxSizeMb} MB.`, false);
            return;
        }

        progressModal.style.display = 'flex';
        progressTitle.textContent = 'Mengunggah Berkas...';
        progressStatus.textContent = 'Menyiapkan unggahan berkas ke server...';
        progressBar.style.width = '0%';
        progressPercent.textContent = '0%';

        try {
            const data = await uploadFileInChunks(file, {
                progressTitle,
                progressStatus,
                progressBar,
                progressPercent,
            });

            if (!data || !data.success) {
                throw new ChunkRequestError((data && data.message) || 'Gagal mengunggah berkas.', { status: 422 });
            }

            const totalRows = data.total_rows;
            const tempPath = data.temp_path;

            if (totalRows <= 0) {
                throw new ChunkRequestError('Berkas Excel tidak memiliki baris data (kosong).', { status: 422 });
            }

            progressTitle.textContent = 'Memvalidasi Data...';
            progressBar.style.width = '0%';
            progressPercent.textContent = '0%';

            const rowChunkSize = Math.max(100, Number(config.rowChunkSize) || CHUNK_SIZE);
            startValidationFrom(tempPath, 2, rowChunkSize, totalRows, []);
        } catch (err) {
            progressModal.style.display = 'none';
            let errMsg = (err && err.message) ? err.message : 'Terjadi kesalahan koneksi saat mengunggah berkas.';
            if (errMsg.includes('Failed to fetch') || errMsg.includes('NetworkError')) {
                errMsg = 'Koneksi ke server terputus saat mengunggah berkas. Pastikan server aplikasi masih berjalan lalu coba lagi.';
            }
            showGenericError(errMsg, false);
        }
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
