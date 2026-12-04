import { CHUNK_SIZE, runChunkedRequest } from './import-chunk-runner.js';

document.addEventListener('DOMContentLoaded', function() {
    const confirmForm = document.getElementById('confirmForm');
    if (!confirmForm) return;

    const config = window.ConfirmImportData || {};
    const tempPath = config.tempPath || '';
    const previewTotalRows = config.previewTotalRows || 0;
    const processChunkRoute = config.processChunkRoute || '';
    const csrfToken = config.csrfToken || '';
    const inputDataUrl = config.inputDataUrl || '/';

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

            startImportFrom(path, offset, limit, totalRows);
        });
    }

    confirmForm.addEventListener('submit', function(e) {
        e.preventDefault();
        pendingResumeState = null;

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

        startImportFrom(tempPath, 2, CHUNK_SIZE, previewTotalRows);
    });

    function startImportFrom(path, offset, limit, totalRows) {
        runChunkedRequest({
            route: processChunkRoute,
            csrfToken,
            tempPath: path,
            mode: 'import',
            totalRows,
            offset,
            limit,
            verbActive: 'Menyimpan',
            verbRetry: 'penyimpanan',
            verbError: 'menyimpan',
            progressStatus: document.getElementById('progressStatus'),
            progressBar: document.getElementById('progressBar'),
            progressPercent: document.getElementById('progressPercent'),
            onComplete: () => {
                const modal = document.getElementById('progressModal');
                if (modal) modal.style.display = 'none';
                window.location.href = inputDataUrl;
            },
            onFail: ({ message, canResume, resumeOffset, limit: chunkLimit }) => {
                const modal = document.getElementById('progressModal');
                if (modal) modal.style.display = 'none';
                if (canResume) {
                    pendingResumeState = { path, offset: resumeOffset, limit: chunkLimit, totalRows };
                }
                showGenericError(message, canResume);
            },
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
            row.style.display = (index >= start && index < end) ? 'table-row' : 'none';
        });

        const tableShown = document.getElementById('tableShown');
        const tableTotal = document.getElementById('tableTotal');
        const pageText = document.getElementById('pageText');

        if (tableShown) tableShown.textContent = Math.min(perPage, totalRows - start);
        if (tableTotal) tableTotal.textContent = totalRows;
        if (pageText) pageText.textContent = `${totalRows > 0 ? start + 1 : 0} - ${end} / ${totalRows}`;

        const prevBtn = document.getElementById('prevPageBtn');
        const nextBtn = document.getElementById('nextPageBtn');

        if (prevBtn) {
            prevBtn.disabled = currentPage <= 1;
            prevBtn.style.opacity = currentPage <= 1 ? '0.5' : '1';
        }
        if (nextBtn) {
            nextBtn.disabled = currentPage >= totalPages;
            nextBtn.style.opacity = currentPage >= totalPages ? '0.5' : '1';
        }
    }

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

    const closeBtns = document.querySelectorAll('.close-btn, .btn-red');
    closeBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const errorModal = document.getElementById('genericErrorModal');
            if (errorModal) errorModal.style.display = 'none';
        });
    });

    if (totalRows > 0) {
        renderTable();
    }
});
