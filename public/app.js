(() => {
    'use strict';

    const addForm = document.getElementById('addForm');
    const urlInput = document.getElementById('urlInput');
    const addBtn = document.getElementById('addBtn');
    const jobsEl = document.getElementById('jobs');
    const emptyEl = document.getElementById('empty');
    const noticeEl = document.getElementById('notice');
    const refreshBtn = document.getElementById('refreshBtn');
    const installBtn = document.getElementById('installBtn');

    const JOB_LABELS = {
        queued: 'Queued',
        running: 'Running',
        completed: 'Done',
        partial: 'Partial',
        failed: 'Failed',
    };

    const ITEM_LABELS = {
        queued: 'Queued',
        resolving: 'Reading metadata',
        downloading: 'Downloading',
        tagging: 'Tagging',
        done: 'Done',
        skipped: 'Skipped',
        failed: 'Failed',
    };

    let jobs = [];
    let highlightId = null;
    let highlightScrolled = false;
    let pollTimer = null;
    let loadingJobs = false;
    let installPrompt = null;
    let lastSignature = '';
    let flashTimer = null;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null && text !== '') {
            node.textContent = String(text);
        }
        return node;
    }

    async function api(path, options = {}) {
        const response = await fetch(path, {
            ...options,
            headers: {
                Accept: 'application/json',
                ...(options.headers || {}),
            },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(data.error || `Request failed (${response.status})`);
        }
        return data;
    }

    function showNotice(kind, message, options = {}) {
        window.clearTimeout(flashTimer);
        noticeEl.hidden = false;
        noticeEl.className = `notice ${kind}`;
        noticeEl.textContent = message;
        noticeEl.toggleAttribute('data-offline', Boolean(options.offline));
        if (options.flash) {
            flashTimer = window.setTimeout(() => {
                noticeEl.hidden = true;
            }, options.flash);
        }
    }

    function hideNotice() {
        noticeEl.hidden = true;
        noticeEl.textContent = '';
    }

    function timeLabel(seconds) {
        if (!seconds) {
            return '';
        }
        return new Date(seconds * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function shortUrl(url) {
        try {
            const parsed = new URL(url);
            return parsed.hostname.replace(/^www\./, '') + parsed.pathname + parsed.search;
        } catch {
            return url;
        }
    }

    function jobTitle(job) {
        if (job.title) {
            return job.title;
        }
        return job.kind === 'playlist' ? 'YouTube playlist' : 'YouTube video';
    }

    function countsText(job) {
        const counts = job.counts;
        if (!counts.total) {
            if (job.status === 'queued') {
                return 'Waiting for the worker';
            }
            if (job.status === 'running') {
                return 'Reading the link…';
            }
            return '';
        }
        const parts = [`${counts.done + counts.skipped} of ${counts.total} ready`];
        if (counts.skipped) {
            parts.push(`${counts.skipped} skipped`);
        }
        if (counts.failed) {
            parts.push(`${counts.failed} failed`);
        }
        if (counts.pending) {
            parts.push(`${counts.pending} pending`);
        }
        return parts.join(' · ');
    }

    function renderItem(item) {
        const row = el('li', `item ${item.status}`);
        row.append(el('span', 'item-dot'));

        const main = el('div', 'item-main');
        main.append(el('p', 'item-title', item.title || item.video_id || 'Video'));

        const metaParts = [];
        if (Array.isArray(item.artists) && item.artists.length) {
            metaParts.push(item.artists.join(', '));
        }
        if (item.album) {
            metaParts.push(item.album);
        }
        if (metaParts.length) {
            main.append(el('p', 'item-meta', metaParts.join(' · ')));
        }
        if (item.file) {
            const fileLabel = item.status === 'skipped' ? `Already saved: ${item.file}` : item.file;
            main.append(el('p', 'item-file', fileLabel));
        }
        if (item.error) {
            main.append(el('p', 'item-error', item.error));
        }
        row.append(main);
        row.append(el('span', 'item-status', ITEM_LABELS[item.status] || item.status));

        return row;
    }

    function renderJob(job) {
        const card = el('section', `job${job.id === highlightId ? ' highlight' : ''}`);
        card.dataset.jobId = String(job.id);

        const head = el('div', 'job-head');
        const titleWrap = el('div', 'job-title-wrap');
        titleWrap.append(el('h3', 'job-title', jobTitle(job)));
        const link = el('a', 'job-source', shortUrl(job.url));
        link.href = job.url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        titleWrap.append(link);
        head.append(titleWrap);
        head.append(el('span', `pill ${job.status}`, JOB_LABELS[job.status] || job.status));
        card.append(head);

        const summary = el('div', 'job-summary');
        summary.append(el('span', '', countsText(job)));
        summary.append(el('span', '', timeLabel(job.created_at)));
        card.append(summary);

        const total = job.counts.total;
        const finished = job.counts.done + job.counts.skipped + job.counts.failed;
        const indeterminate = job.status === 'running' && total === 0;
        const progress = el('div', `progress${indeterminate ? ' indeterminate' : ''}`);
        const bar = el('div', 'progress-bar');
        bar.style.width = total > 0 ? `${Math.round((finished / total) * 100)}%` : '0%';
        progress.append(bar);
        card.append(progress);

        if (job.error) {
            card.append(el('p', 'job-error', job.error));
        }

        if (job.items.length) {
            const list = el('ul', 'items');
            for (const item of job.items) {
                list.append(renderItem(item));
            }
            card.append(list);
        }

        const canRetry = job.status === 'failed' || job.status === 'partial';
        if (canRetry) {
            const actions = el('div', 'job-actions');
            const retry = el('button', 'btn ghost small', 'Retry failed');
            retry.type = 'button';
            retry.dataset.retry = String(job.id);
            actions.append(retry);
            card.append(actions);
        }

        return card;
    }

    function renderJobs() {
        const signature = JSON.stringify({ highlightId, jobs });
        if (signature === lastSignature) {
            return;
        }
        lastSignature = signature;

        jobsEl.replaceChildren(...jobs.map(renderJob));
        emptyEl.hidden = jobs.length > 0;

        if (highlightId && !highlightScrolled) {
            const node = jobsEl.querySelector(`[data-job-id="${highlightId}"]`);
            if (node) {
                node.scrollIntoView({ behavior: 'smooth', block: 'start' });
                highlightScrolled = true;
            }
        }
    }

    function hasActiveJob() {
        return jobs.some((job) => job.status === 'queued' || job.status === 'running');
    }

    function schedulePoll() {
        window.clearTimeout(pollTimer);
        const delay = document.hidden ? 10000 : (hasActiveJob() ? 1500 : 8000);
        pollTimer = window.setTimeout(async () => {
            if (!document.hidden) {
                await loadJobs(true);
            }
            schedulePoll();
        }, delay);
    }

    async function loadJobs(silent) {
        if (loadingJobs) {
            return;
        }
        loadingJobs = true;
        try {
            const data = await api('/api/jobs?limit=30');
            jobs = Array.isArray(data.jobs) ? data.jobs : [];
            renderJobs();
            if (noticeEl.hasAttribute('data-offline')) {
                hideNotice();
            }
        } catch (error) {
            if (noticeEl.hidden || noticeEl.hasAttribute('data-offline')) {
                showNotice('error', `Can’t reach SongGrab. Retrying… (${error.message})`, { offline: true });
            }
        } finally {
            loadingJobs = false;
        }
    }

    addForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const value = urlInput.value.trim();
        if (!value) {
            return;
        }

        addBtn.disabled = true;
        addBtn.textContent = 'Adding…';
        try {
            const data = await api('/api/jobs', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ url: value }),
            });
            urlInput.value = '';
            highlightId = data.job.id;
            highlightScrolled = false;
            showNotice('success', 'Added to the download queue.', { flash: 4000 });
            await loadJobs(true);
            schedulePoll();
        } catch (error) {
            showNotice('error', error.message);
        } finally {
            addBtn.disabled = false;
            addBtn.textContent = 'Download';
        }
    });

    jobsEl.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-retry]');
        if (!button) {
            return;
        }
        button.disabled = true;
        button.textContent = 'Retrying…';
        try {
            const data = await api(`/api/jobs/${button.dataset.retry}/retry`, { method: 'POST' });
            highlightId = data.job.id;
            highlightScrolled = false;
            await loadJobs(true);
            schedulePoll();
        } catch (error) {
            showNotice('error', error.message);
            button.disabled = false;
            button.textContent = 'Retry failed';
        }
    });

    refreshBtn.addEventListener('click', async () => {
        refreshBtn.disabled = true;
        await loadJobs(false);
        schedulePoll();
        refreshBtn.disabled = false;
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            loadJobs(true).then(schedulePoll);
        } else {
            schedulePoll();
        }
    });

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        installPrompt = event;
        installBtn.hidden = false;
    });

    installBtn.addEventListener('click', async () => {
        if (!installPrompt) {
            return;
        }
        installPrompt.prompt();
        await installPrompt.userChoice.catch(() => null);
        installPrompt = null;
        installBtn.hidden = true;
    });

    window.addEventListener('appinstalled', () => {
        installPrompt = null;
        installBtn.hidden = true;
    });

    const params = new URLSearchParams(window.location.search);
    const sharedJob = Number.parseInt(params.get('job') || '', 10);
    if (Number.isInteger(sharedJob) && sharedJob > 0) {
        highlightId = sharedJob;
    }
    const shareError = params.get('share_error');
    if (shareError) {
        showNotice('error', shareError);
    }
    if (params.has('job') || params.has('share_error')) {
        params.delete('job');
        params.delete('share_error');
        const rest = params.toString();
        window.history.replaceState(null, '', window.location.pathname + (rest ? `?${rest}` : ''));
    }

    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js').catch((error) => {
                console.warn('SongGrab: service worker registration failed', error);
            });
        });
    }

    loadJobs(false).then(schedulePoll);
})();
