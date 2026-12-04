document.addEventListener('DOMContentLoaded', function() {
    const confirmForm = document.getElementById('confirmForm');
    if (!confirmForm) return;

    // Use window.ConfirmImportData injected from Blade
    const config = window.ConfirmImportData || {};
    const tempPath = config.tempPath || '';
    const previewTotalRows = config.previewTotalRows || 0;
    const processChunkRoute = config.processChunkRoute || '';
    const csrfToken = config.csrfToken || '';
    const inputDataUrl = config.inputDataUrl || '/';

    const CHUNK_SIZE = 1000;
    const MAX_CHUNK_RETRIES = 3;
    const CHUNK_DELAY_MS = 100;

    const resumeChunkBtn = document.getElementById('resumeChunkBtn');
    let pendingResumeState = null;

    if (resumeChunkBtn) {
        resumeChunkBtn.addEventListener('click', () => {
            if (!pendingResumeState) return;
            const { path, offset, limit, totalRows } = pendingResumeState;
            pendingResumeState = null;

            const errorModal = document.getElementById('genericErrorModal');
            const progressModal = document.getElementById('progressModal');
            if (errorModal) errorModal.style.display = 'none';
            if (progressModal) progressModal.style.display = 'flex';

            importChunk(path, offset, limit, totalRows, 0);
        });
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

    confirmForm.addEventListener('submit', function(e) {
        e.preventDefault();

        pendingResumeState = null;

        // Show Progress Modal
        const progressModal = document.getElementById('progressModal');
        const progressTitle = document.getElementById('progressTitle');
        const progressStatus = document.getElementById('progressStatus');
        const progressBar = document.getElementById('progressBar');
        const progressPercent = document.getElementById('progressPercent');

        if (progressModal) progressModal.style.display = 'flex';
        if (progressTitle) progressTitle.textContent = 'Menyimpan ke Database...';
        if (progressStatus) progressStatus.textContent = 'Menyiapkan penyimpanan...';
        if (progressBar) progressBar.style.width = '0%';
        if (progressPercent) progressPercent.textContent = '0%';

        // Start importing in chunks
        importChunk(tempPath, 2, CHUNK_SIZE, previewTotalRows, 0);
    });

    function importChunk(path, offset, limit, totalRows, retryCount) {
        const progressStatus = document.getElementById('progressStatus');
        const progressBar = document.getElementById('progressBar');
        const progressPercent = document.getElementById('progressPercent');

        const endRow = Math.min(offset + limit - 1, totalRows + 1);
        const displayStart = offset - 1;
        const displayEnd = endRow - 1;

        if (progressStatus) {
            progressStatus.textContent = retryCount > 0
                ? `Mencoba ulang penyimpanan baris ${displayStart} s/d ${displayEnd} dari ${totalRows} (percobaan ${retryCount}/${MAX_CHUNK_RETRIES})...`
                : `Menyimpan baris ${displayStart} s/d ${displayEnd} dari ${totalRows}...`;
        }

        const processed = offset - 2;
        const percent = totalRows > 0 ? Math.floor((processed / totalRows) * 100) : 0;
        if (progressBar) progressBar.style.width = `${percent}%`;
        if (progressPercent) progressPercent.textContent = `${percent}%`;

        fetch(processChunkRoute, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify({
                temp_path: path,
                mode: 'import',
                offset: offset,
                limit: limit
            })
        })
        .catch(networkErr => {
            throw {
                isNetworkError: true,
                message: `Koneksi ke server terputus saat menyimpan baris ${offset} - ${endRow} (${networkErr.message || 'NetworkError'}).`
            };
        })
        .then(response => {
            if (!response.ok) {
                return parseErrorResponse(response, `saat menyimpan baris ${offset} - ${endRow}`);
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                const nextOffset = offset + limit;
                if (nextOffset <= totalRows + 1) {
                    setTimeout(() => {
                        importChunk(path, nextOffset, limit, totalRows, 0);
                    }, CHUNK_DELAY_MS);
                } else {
                    if (progressBar) progressBar.style.width = '100%';
                    if (progressPercent) progressPercent.textContent = '100%';

                    setTimeout(() => {
                        const modal = document.getElementById('progressModal');
                        if (modal) modal.style.display = 'none';
                        window.location.href = inputDataUrl;
                    }, 400);
                }
            } else {
                throw { status: 422, message: data.message || 'Gagal menyimpan data.' };
            }
        })
        .catch(err => {
            if (isRetryableError(err) && retryCount < MAX_CHUNK_RETRIES) {
                const nextAttempt = retryCount + 1;
                const delayMs = 2000 * Math.pow(2, retryCount); // 2s, 4s, 8s
                const delaySec = Math.round(delayMs / 1000);
                if (progressStatus) {
                    progressStatus.textContent = `Gangguan koneksi/server pada baris ${displayStart}–${displayEnd}. Mencoba ulang (${nextAttempt}/${MAX_CHUNK_RETRIES}) dalam ${delaySec} detik...`;
                }

                setTimeout(() => {
                    importChunk(path, offset, limit, totalRows, nextAttempt);
                }, delayMs);
                return;
            }

            const modal = document.getElementById('progressModal');
            if (modal) modal.style.display = 'none';

            const canResume = isRetryableError(err);
            if (canResume) {
                pendingResumeState = { path, offset, limit, totalRows };
            }
            const msg = (err && err.message) ? err.message : `Terjadi kesalahan saat menyimpan baris ${offset} - ${endRow}.`;
            showGenericError(msg, canResume);
        });
    }

    function showGenericError(message, showResume = false) {
        const errorContent = document.getElementById('genericErrorContent');
        const errorModal = document.getElementById('genericErrorModal');
        if (errorContent) errorContent.textContent = message;
        if (resumeChunkBtn) {
            resumeChunkBtn.style.display = showResume ? 'inline-flex' : 'none';
        }
        if (errorModal) errorModal.style.display = 'flex';
    }

    // Pagination Logic
    const allRows = document.querySelectorAll('.preview-row');
    const totalRows = allRows.length;
    const perPage = 100;
    let currentPage = 1;
    const totalPages = Math.ceil(totalRows / perPage);

    function renderTable() {
        const start = (currentPage - 1) * perPage;
        const end = Math.min(start + perPage, totalRows);

        allRows.forEach((row, index) => {
            if (index >= start && index < end) {
                row.style.display = 'table-row';
            } else {
                row.style.display = 'none';
            }
        });

        const tableShown = document.getElementById('tableShown');
        const tableTotal = document.getElementById('tableTotal');
        const pageText = document.getElementById('pageText');

        if (tableShown) tableShown.textContent = Math.min(perPage, totalRows - start);
        if (tableTotal) tableTotal.textContent = totalRows;
        if (pageText) pageText.textContent = `${totalRows > 0 ? start + 1 : 0} - ${end} / ${totalRows}`;

        const prevBtn = document.getElementById('prevPageBtn');
        const nextBtn = document.getElementById('nextPageBtn');

        if (currentPage <= 1) {
            if (prevBtn) {
                prevBtn.disabled = true;
                prevBtn.style.opacity = '0.5';
            }
        } else {
            if (prevBtn) {
                prevBtn.disabled = false;
                prevBtn.style.opacity = '1';
            }
        }

        if (currentPage >= totalPages) {
            if (nextBtn) {
                nextBtn.disabled = true;
                nextBtn.style.opacity = '0.5';
            }
        } else {
            if (nextBtn) {
                nextBtn.disabled = false;
                nextBtn.style.opacity = '1';
            }
        }
    }

    // Attach to window so buttons can call them
    window.prevPage = function() {
        if (currentPage > 1) {
            currentPage--;
            renderTable();
        }
    };

    window.nextPage = function() {
        if (currentPage < totalPages) {
            currentPage++;
            renderTable();
        }
    };

    // Attach close button for error modal
    const closeBtns = document.querySelectorAll('.close-btn, .btn-red');
    closeBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const errorModal = document.getElementById('genericErrorModal');
            if (errorModal) errorModal.style.display = 'none';
        });
    });

    // Initial render
    if (totalRows > 0) {
        renderTable();
    }
});
