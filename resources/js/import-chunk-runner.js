export const CHUNK_SIZE = 1000;
export const MAX_CHUNK_RETRIES = 3;
export const CHUNK_DELAY_MS = 100;

export class ChunkRequestError extends Error {
    constructor(message, { status = null, retryable = false } = {}) {
        super(message);
        this.name = 'ChunkRequestError';
        this.status = status;
        this.retryable = retryable;
    }
}

export function isRetryableStatus(status) {
    return typeof status === 'number' && (status >= 500 || status === 408 || status === 429);
}

export function isRetryableError(err) {
    if (!err) return true;
    if (err instanceof ChunkRequestError) return err.retryable;
    if (err instanceof SyntaxError || err instanceof TypeError) return true;
    return isRetryableStatus(err.status);
}

export function parseErrorResponse(response, context) {
    const status = response.status;
    const retryable = isRetryableStatus(status);
    const contentType = response.headers.get('content-type') || '';

    if (contentType.includes('application/json')) {
        return response.json()
            .then(body => {
                const detail = body && typeof body.message === 'string' && body.message.trim() !== ''
                    ? `[HTTP ${status}] ${body.message.trim()} (${context}).`
                    : `Kesalahan Server (HTTP ${status}) ${context}.`;
                throw new ChunkRequestError(detail, { status, retryable });
            })
            .catch(err => {
                if (err instanceof ChunkRequestError) throw err;
                throw new ChunkRequestError(`Kesalahan Server (HTTP ${status}) ${context}.`, { status, retryable });
            });
    }

    return response.text().then(() => {
        throw new ChunkRequestError(
            `Kesalahan Server (HTTP ${status}) ${context}. Silakan periksa log server untuk detail.`,
            { status, retryable }
        );
    });
}

function parseJsonSafe(response, context) {
    return response.json().catch(() => {
        throw new ChunkRequestError(
            `Respons server terpotong atau tidak valid ${context}.`,
            { status: response.status, retryable: true }
        );
    });
}

/**
 * Run a sequential chunked POST loop with exponential-backoff auto-retry and resume state.
 */
export function runChunkedRequest({
    route,
    csrfToken,
    tempPath,
    mode,
    totalRows,
    offset = 2,
    limit = CHUNK_SIZE,
    retryCount = 0,
    verbActive,
    verbRetry,
    verbError,
    progressStatus,
    progressBar,
    progressPercent,
    onChunkData,
    onComplete,
    onFail,
}) {
    const endRow = Math.min(offset + limit - 1, totalRows + 1);
    const displayStart = offset - 1;
    const displayEnd = endRow - 1;
    const context = `saat ${verbError} baris ${offset} - ${endRow}`;

    if (progressStatus) {
        progressStatus.textContent = retryCount > 0
            ? `Mencoba ulang ${verbRetry} baris ${displayStart} s/d ${displayEnd} dari ${totalRows} (percobaan ${retryCount}/${MAX_CHUNK_RETRIES})...`
            : `${verbActive} baris ${displayStart} s/d ${displayEnd} dari ${totalRows}...`;
    }

    const processed = offset - 2;
    const percent = totalRows > 0 ? Math.floor((processed / totalRows) * 100) : 0;
    if (progressBar) progressBar.style.width = `${percent}%`;
    if (progressPercent) progressPercent.textContent = `${percent}%`;

    fetch(route, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        },
        body: JSON.stringify({
            temp_path: tempPath,
            mode,
            offset,
            limit,
        }),
    })
    .catch(networkErr => {
        throw new ChunkRequestError(
            `Koneksi ke server terputus ${context} (${networkErr.message || 'NetworkError'}).`,
            { retryable: true }
        );
    })
    .then(response => {
        if (!response.ok) {
            return parseErrorResponse(response, context);
        }
        return parseJsonSafe(response, context);
    })
    .then(data => {
        if (!data || !data.success) {
            throw new ChunkRequestError(
                (data && data.message) ? data.message : `Gagal memproses data ${context}.`,
                { status: 422, retryable: false }
            );
        }

        if (onChunkData) {
            onChunkData(data);
        }

        const nextOffset = offset + limit;
        if (nextOffset <= totalRows + 1) {
            setTimeout(() => {
                runChunkedRequest({
                    route, csrfToken, tempPath, mode, totalRows,
                    offset: nextOffset, limit, retryCount: 0,
                    verbActive, verbRetry, verbError,
                    progressStatus, progressBar, progressPercent,
                    onChunkData, onComplete, onFail,
                });
            }, CHUNK_DELAY_MS);
        } else {
            if (progressBar) progressBar.style.width = '100%';
            if (progressPercent) progressPercent.textContent = '100%';
            setTimeout(() => onComplete(), 400);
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
                runChunkedRequest({
                    route, csrfToken, tempPath, mode, totalRows,
                    offset, limit, retryCount: nextAttempt,
                    verbActive, verbRetry, verbError,
                    progressStatus, progressBar, progressPercent,
                    onChunkData, onComplete, onFail,
                });
            }, delayMs);
            return;
        }

        const canResume = isRetryableError(err);
        const msg = (err && err.message) ? err.message : `Terjadi kesalahan ${context}.`;
        onFail({ message: msg, canResume, resumeOffset: offset, limit });
    });
}
