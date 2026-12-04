const uploadZone = document.getElementById('uploadZone');
const fileInput = document.getElementById('fileInput');
const uploadProgress = document.getElementById('uploadProgress');
const uploadForm = document.getElementById('uploadForm');
const resumeChunkBtn = document.getElementById('resumeChunkBtn');

const CHUNK_SIZE = 1000;
const MAX_CHUNK_RETRIES = 3;
const CHUNK_DELAY_MS = 100;

let pendingResumeState = null;

if (resumeChunkBtn) {
    resumeChunkBtn.addEventListener('click', () => {
        if (!pendingResumeState) return;
        const { tempPath, offset, limit, totalRows, allErrors } = pendingResumeState;
        pendingResumeState = null;
        document.getElementById('genericErrorModal').style.display = 'none';
        document.getElementById('progressModal').style.display = 'flex';
        validateChunk(tempPath, offset, limit, totalRows, allErrors, 0);
    });
}

if (uploadZone && fileInput) {
    // Drag & Drop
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

    // File input change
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

function isRetryableError(err) {
    if (!err) return true;
    if (err.isNetworkError) return true;
    if (typeof err.status === 'number') {
        return err.status >= 500 || err.status === 408 || err.status === 429;
    }
    return false;
}

function parseErrorResponse(response, fallbackContext) {
    const status = response.status;
    const contentType = response.headers.get('content-type') || '';

    if (contentType.includes('application/json')) {
        return response.json()
            .then(body => {
                const msg = body && typeof body.message === 'string' && body.message.trim() !== ''
                    ? body.message.trim()
                    : `Kesalahan Server (HTTP ${status}) ${fallbackContext}.`;
                throw { status, message: msg };
            })
            .catch(err => {
                if (err && typeof err.status === 'number') throw err;
                throw { status, message: `Kesalahan Server (HTTP ${status}) ${fallbackContext}.` };
            });
    }

    return response.text().then(() => {
        throw { status, message: `Kesalahan Server (HTTP ${status}) ${fallbackContext}. Silakan periksa log server untuk detail.` };
    });
}

// Intercept form submit for AJAX chunk validation
if (uploadForm) {
    uploadForm.addEventListener('submit', function(e) {
        e.preventDefault();

        const file = fileInput.files[0];
        if (!file) return;

        pendingResumeState = null;

        // Show Progress Modal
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

        // Check file size limit (10MB matching backend validation)
        const maxSize = 10 * 1024 * 1024;
        if (file.size > maxSize) {
            progressModal.style.display = 'none';
            showGenericError(`Ukuran file terlalu besar (${formatSize(file.size)}). Maksimal ukuran file adalah 10 MB.`, false);
            return;
        }

        // Prepare upload data
        const formData = new FormData();
        formData.append('file', file);
        formData.append('_token', window.InputConfig.csrfToken);

        fetch(window.InputConfig.uploadRoute, {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json'
            }
        })
        .then(response => {
            if (!response.ok) {
                if (response.status === 413) {
                    throw { status: 413, message: 'Ukuran file terlalu besar (Content Too Large). Konfigurasi server PHP (post_max_size / upload_max_filesize) Anda menolak file ini.' };
                }
                return parseErrorResponse(response, 'saat mengunggah berkas');
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                const totalRows = data.total_rows;
                const tempPath = data.temp_path;

                if (totalRows <= 0) {
                    throw { status: 422, message: 'Berkas Excel tidak memiliki baris data (kosong).' };
                }

                // Start validating in chunks
                const allErrors = [];
                validateChunk(tempPath, 2, CHUNK_SIZE, totalRows, allErrors, 0);
            } else {
                throw { status: 422, message: data.message || 'Gagal mengunggah berkas.' };
            }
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

function validateChunk(tempPath, offset, limit, totalRows, allErrors, retryCount) {
    const progressStatus = document.getElementById('progressStatus');
    const progressBar = document.getElementById('progressBar');
    const progressPercent = document.getElementById('progressPercent');

    const endRow = Math.min(offset + limit - 1, totalRows + 1);
    const displayStart = offset - 1;
    const displayEnd = endRow - 1;

    progressStatus.textContent = retryCount > 0
        ? `Mencoba ulang validasi baris ${displayStart} s/d ${displayEnd} dari ${totalRows} (percobaan ${retryCount}/${MAX_CHUNK_RETRIES})...`
        : `Memvalidasi baris ${displayStart} s/d ${displayEnd} dari ${totalRows}...`;

    const processed = offset - 2;
    const percent = Math.floor((processed / totalRows) * 100);
    progressBar.style.width = `${percent}%`;
    progressPercent.textContent = `${percent}%`;

    fetch(window.InputConfig.processChunkRoute, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': window.InputConfig.csrfToken
        },
        body: JSON.stringify({
            temp_path: tempPath,
            mode: 'validate',
            offset: offset,
            limit: limit
        })
    })
    .catch(networkErr => {
        throw {
            isNetworkError: true,
            message: `Koneksi ke server terputus saat memvalidasi baris ${offset} - ${endRow} (${networkErr.message || 'NetworkError'}).`
        };
    })
    .then(response => {
        if (!response.ok) {
            return parseErrorResponse(response, `saat memvalidasi baris ${offset} - ${endRow}`);
        }
        return response.json();
    })
    .then(data => {
        if (data.success) {
            if (data.errors && data.errors.length > 0) {
                allErrors.push(...data.errors);
            }

            const nextOffset = offset + limit;
            if (nextOffset <= totalRows + 1) {
                setTimeout(() => {
                    validateChunk(tempPath, nextOffset, limit, totalRows, allErrors, 0);
                }, CHUNK_DELAY_MS);
            } else {
                progressBar.style.width = '100%';
                progressPercent.textContent = '100%';

                setTimeout(() => {
                    document.getElementById('progressModal').style.display = 'none';

                    if (allErrors.length > 0) {
                        renderValidationErrors(allErrors);
                    } else {
                        window.location.href = window.InputConfig.confirmShowRoute;
                    }
                }, 400);
            }
        } else {
            throw { status: 422, message: data.message || 'Gagal memproses validasi data.' };
        }
    })
    .catch(err => {
        if (isRetryableError(err) && retryCount < MAX_CHUNK_RETRIES) {
            const nextAttempt = retryCount + 1;
            const delayMs = 2000 * Math.pow(2, retryCount); // 2s, 4s, 8s
            const delaySec = Math.round(delayMs / 1000);
            progressStatus.textContent = `Gangguan koneksi/server pada baris ${displayStart}–${displayEnd}. Mencoba ulang (${nextAttempt}/${MAX_CHUNK_RETRIES}) dalam ${delaySec} detik...`;

            setTimeout(() => {
                validateChunk(tempPath, offset, limit, totalRows, allErrors, nextAttempt);
            }, delayMs);
            return;
        }

        document.getElementById('progressModal').style.display = 'none';
        const canResume = isRetryableError(err);
        if (canResume) {
            pendingResumeState = { tempPath, offset, limit, totalRows, allErrors };
        }
        const msg = (err && err.message) ? err.message : `Terjadi kesalahan saat memvalidasi baris ${offset} - ${endRow}.`;
        showGenericError(msg, canResume);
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
