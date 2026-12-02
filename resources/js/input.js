const uploadZone = document.getElementById('uploadZone');
const fileInput = document.getElementById('fileInput');
const uploadProgress = document.getElementById('uploadProgress');
const uploadForm = document.getElementById('uploadForm');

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

async function parseErrorResponse(response) {
    const contentType = response.headers.get("content-type") || "";
    if (response.status === 413) {
        return { message: 'Ukuran potongan file ditolak oleh server (413 Content Too Large). Periksa batas post_max_size / client_max_body_size server.' };
    }
    if (response.status === 419) {
        return { message: 'Sesi halaman telah habis (CSRF Token kedaluwarsa). Silakan muat ulang halaman lalu coba unggah kembali.' };
    }
    if (contentType.indexOf("application/json") !== -1) {
        try {
            return await response.json();
        } catch (_) {
            return { message: `Kesalahan Server (${response.status}): Respon JSON tidak valid.` };
        }
    }
    return { message: `Kesalahan Server (${response.status}): Silakan periksa log server untuk detail.` };
}

async function sendChunkWithRetry(url, formData, csrfToken, maxAttempts = 2) {
    let lastError;
    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            });

            if (!response.ok) {
                throw await parseErrorResponse(response);
            }

            return await response.json();
        } catch (err) {
            lastError = err;
            const msg = (err && err.message) ? err.message : '';
            const isNetworkError = msg.includes('Failed to fetch') || msg.includes('NetworkError');
            if (!isNetworkError || attempt >= maxAttempts) {
                throw err;
            }
            await new Promise(resolve => setTimeout(resolve, 600));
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

    elements.progressTitle.textContent = "Mengunggah Berkas...";

    let finalData = null;

    for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex++) {
        const start = chunkIndex * chunkSize;
        const end = Math.min(start + chunkSize, file.size);
        const chunkBlob = file.slice(start, end);

        const percentBefore = Math.floor((chunkIndex / totalChunks) * 100);
        elements.progressBar.style.width = `${percentBefore}%`;
        elements.progressPercent.textContent = `${percentBefore}%`;
        elements.progressStatus.textContent = totalChunks > 1
            ? `Mengunggah berkas (bagian ${chunkIndex + 1} dari ${totalChunks})...`
            : "Mengunggah berkas ke server...";

        const formData = new FormData();
        formData.append('chunk', chunkBlob, `part_${chunkIndex}.bin`);
        formData.append('upload_id', uploadId);
        formData.append('chunk_index', String(chunkIndex));
        formData.append('total_chunks', String(totalChunks));
        formData.append('filename', file.name);
        formData.append('total_size', String(file.size));
        formData.append('_token', config.csrfToken);

        const data = await sendChunkWithRetry(uploadChunkRoute, formData, config.csrfToken);

        if (!data.success) {
            throw { message: data.message || "Gagal mengunggah potongan berkas." };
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

// Intercept form submit for AJAX chunked upload + chunk validation
if (uploadForm) {
    uploadForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        
        const file = fileInput.files[0];
        if (!file) return;

        const config = window.InputConfig || {};
        const maxSize = Number(config.maxFileSizeBytes) || (50 * 1024 * 1024);
        const maxSizeMb = Number(config.maxFileSizeMb) || Math.round(maxSize / (1024 * 1024));

        // Show Progress Modal
        const progressModal = document.getElementById('progressModal');
        const progressTitle = document.getElementById('progressTitle');
        const progressStatus = document.getElementById('progressStatus');
        const progressBar = document.getElementById('progressBar');
        const progressPercent = document.getElementById('progressPercent');

        const ext = (file.name.split('.').pop() || '').toLowerCase();
        if (ext !== 'xlsx' && ext !== 'csv') {
            showGenericError('Format file tidak didukung. Harus berupa .xlsx atau .csv.');
            return;
        }

        if (file.size <= 0) {
            showGenericError('File yang dipilih kosong (0 B).');
            return;
        }

        if (file.size > maxSize) {
            showGenericError(`Ukuran file terlalu besar (${formatSize(file.size)}). Maksimal ukuran file adalah ${maxSizeMb} MB.`);
            return;
        }

        progressModal.style.display = 'flex';
        progressTitle.textContent = "Mengunggah Berkas...";
        progressStatus.textContent = "Menyiapkan unggahan berkas ke server...";
        progressBar.style.width = "0%";
        progressPercent.textContent = "0%";

        try {
            const data = await uploadFileInChunks(file, {
                progressTitle,
                progressStatus,
                progressBar,
                progressPercent
            });

            if (data && data.success) {
                const totalRows = data.total_rows;
                const tempPath = data.temp_path;

                if (totalRows <= 0) {
                    throw { message: "Berkas Excel tidak memiliki baris data (kosong)." };
                }

                // Switch modal state to row validation
                progressTitle.textContent = "Memvalidasi Data...";
                progressBar.style.width = "0%";
                progressPercent.textContent = "0%";

                // Start validating in chunks
                const rowChunkSize = Math.max(100, Number(config.rowChunkSize) || 1000);
                const allErrors = [];
                validateChunk(tempPath, 2, rowChunkSize, totalRows, allErrors);
            } else {
                throw { message: (data && data.message) || "Gagal mengunggah berkas." };
            }
        } catch (err) {
            progressModal.style.display = 'none';
            let errMsg = (err && err.message) || "Terjadi kesalahan koneksi saat mengunggah berkas.";
            if (errMsg.includes('Failed to fetch') || errMsg.includes('NetworkError')) {
                errMsg = "Koneksi ke server terputus saat mengunggah berkas. Pastikan server aplikasi masih berjalan lalu coba lagi.";
            }
            showGenericError(errMsg);
        }
    });
}

function validateChunk(tempPath, offset, limit, totalRows, allErrors) {
    const progressStatus = document.getElementById('progressStatus');
    const progressBar = document.getElementById('progressBar');
    const progressPercent = document.getElementById('progressPercent');

    // Update status text
    const endRow = Math.min(offset + limit - 1, totalRows + 1);
    progressStatus.textContent = `Memvalidasi baris ${offset - 1} s/d ${endRow - 1} dari ${totalRows}...`;

    // Calculate percentage
    const processed = offset - 2;
    const percent = Math.floor((processed / totalRows) * 100);
    progressBar.style.width = `${percent}%`;
    progressPercent.textContent = `${percent}%`;

    // Process chunk request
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
    .then(response => {
        if (!response.ok) {
            const contentType = response.headers.get("content-type");
            if (contentType && contentType.indexOf("application/json") !== -1) {
                return response.json().then(err => { throw err; });
            } else {
                return response.text().then(text => {
                    throw { message: `Kesalahan Server (${response.status}): Silakan periksa log server untuk detail.` };
                });
            }
        }
        return response.json();
    })
    .then(data => {
        if (data.success) {
            // Collect any validation errors
            if (data.errors && data.errors.length > 0) {
                allErrors.push(...data.errors);
            }

            const nextOffset = offset + limit;
            if (nextOffset <= totalRows + 1) {
                // Process next chunk
                validateChunk(tempPath, nextOffset, limit, totalRows, allErrors);
            } else {
                // Done! Update progress to 100%
                progressBar.style.width = "100%";
                progressPercent.textContent = "100%";
                
                setTimeout(() => {
                    document.getElementById('progressModal').style.display = 'none';

                    if (allErrors.length > 0) {
                        // Render and show errors modal
                        renderValidationErrors(allErrors);
                    } else {
                        // All chunks validated successfully! Redirect to confirm page
                        window.location.href = window.InputConfig.confirmShowRoute;
                    }
                }, 400);
            }
        } else {
            throw { message: data.message || "Gagal memproses validasi data." };
        }
    })
    .catch(err => {
        document.getElementById('progressModal').style.display = 'none';
        showGenericError(err.message || `Terjadi kesalahan saat memvalidasi baris ${offset} - ${endRow}.`);
    });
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
            <td><span class="error-badge" ${isSimilarity ? 'style="background:#fef3c7;color:#b45309"' : ''}>Baris ${lineNum}</span></td>
            <td style="color:#374151;line-height:1.5">
                ${isSimilarity ? '<i class="fas fa-exclamation-triangle" style="color:#d97706;margin-right:4px"></i>' : ''}
                ${message}
            </td>
        `;
        errorTableBody.appendChild(tr);
    });

    document.getElementById('errorModal').style.display = 'flex';
}

function showGenericError(message) {
    document.getElementById('genericErrorContent').textContent = message;
    document.getElementById('genericErrorModal').style.display = 'flex';
}

window.clearFile = clearFile;
