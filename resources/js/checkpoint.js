const root = document.querySelector('[data-wrapped]');

if (root) {
    const chapters = [...root.querySelectorAll('[data-chapter]')];
    const jumpButtons = [...root.querySelectorAll('[data-jump]')];
    const previous = root.querySelector('[data-prev]');
    const next = root.querySelector('[data-next]');
    const finish = root.querySelector('[data-finish]');
    const replay = root.querySelector('[data-replay]');
    const play = root.querySelector('[data-play]');
    const position = root.querySelector('[data-position]');
    const status = root.querySelector('[data-save-message]');
    const retry = root.querySelector('[data-save-retry]');
    const theme = root.querySelector('[data-theme-toggle]');
    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    const tokens = document.querySelector('meta[name="csrf-token"]');
    const numbers = new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 });
    let index = Number(root.dataset.initial);
    let completed = root.dataset.completed === '1';
    let playing = false;
    let timer;
    let animation;
    let saving = false;
    let queued;
    let saveTask = Promise.resolve(true);

    function updateStatus(message = '', recoverable = false) {
        status.textContent = message;
        status.hidden = !message;
        retry.hidden = !recoverable;
    }

    function flush() {
        if (saving || !queued || !root.dataset.progress) return saveTask;
        saving = true;

        saveTask = (async () => {
            while (queued) {
                const payload = queued;
                queued = undefined;
                try {
                    const response = await fetch(root.dataset.progress, {
                        method: 'POST',
                        credentials: 'same-origin',
                        keepalive: true,
                        signal: AbortSignal.timeout(6000),
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': tokens?.content || '',
                        },
                        body: JSON.stringify(payload),
                    });
                    if (response.status === 409) {
                        updateStatus('A new recap is available. Reload this page to save progress on the new edition.');
                        return false;
                    }
                    if (!response.ok) throw new Error('Progress update failed');
                } catch {
                    queued ??= payload;
                    updateStatus('Your progress hasn’t saved yet.', true);
                    return false;
                }
            }
            updateStatus();
            return true;
        })().finally(() => { saving = false; });

        return saveTask;
    }

    function save(event) {
        if (!root.dataset.progress) return Promise.resolve(true);
        queued = { event, chapter: index, run: Number(root.dataset.run) };
        return flush();
    }

    function animateNumbers(chapter) {
        cancelAnimationFrame(animation);
        const counters = [...chapter.querySelectorAll('[data-count]')];
        counters.forEach((counter) => { counter.textContent = numbers.format(Number(counter.dataset.count)); });
        if (reducedMotion.matches || counters.length === 0) return;

        const begun = performance.now();
        const animate = (time) => {
            const progress = Math.min(1, (time - begun) / 470);
            const eased = 1 - (1 - progress) ** 3;
            for (const counter of counters) {
                const value = Number(counter.dataset.count);
                const interpolated = Number.isInteger(value) ? Math.round(value * eased) : value * eased;
                counter.textContent = numbers.format(interpolated);
            }
            if (progress < 1) animation = requestAnimationFrame(animate);
        };
        animation = requestAnimationFrame(animate);
    }

    function schedule() {
        clearTimeout(timer);
        if (playing && index < chapters.length - 1 && !document.hidden) {
            timer = setTimeout(() => go(index + 1, { focus: false }), 12000);
        }
    }

    function setPlaying(value) {
        playing = value && index < chapters.length - 1;
        play.setAttribute('aria-pressed', String(playing));
        play.textContent = playing ? 'Pause' : 'Auto-play';
        schedule();
    }

    function render({ focus = false } = {}) {
        const chapter = chapters[index];
        chapters.forEach((element, number) => { element.hidden = number !== index; });
        jumpButtons.forEach((button, number) => {
            if (number === index) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
            button.toggleAttribute('data-visited', number < index);
        });
        root.dataset.scene = chapter.dataset.chapter;
        root.dataset.ready = '';
        previous.disabled = index === 0;
        const last = index === chapters.length - 1;
        next.hidden = last;
        next.textContent = index === 0 ? 'Start recap' : 'Next';
        finish.hidden = !last || completed;
        replay.hidden = !last;
        play.disabled = last;
        position.textContent = last && completed ? 'Complete' : `${index + 1} / ${chapters.length}`;
        if (last && playing) setPlaying(false);
        animateNumbers(chapter);
        if (focus) {
            chapter.querySelector('h1, h2')?.focus({ preventScroll: true });
            window.scrollTo({ top: 0, behavior: 'instant' });
        }
        schedule();
    }

    function go(number, { focus = true } = {}) {
        if (!Number.isInteger(number) || number < 0 || number >= chapters.length || number === index) return;
        index = number;
        render({ focus });
        void save('progress');
    }

    root.querySelector('.wrapped-track').hidden = false;
    root.querySelector('.wrapped-controls').hidden = false;
    theme.hidden = false;
    theme.setAttribute('aria-pressed', String(document.documentElement.dataset.theme === 'light'));
    theme.addEventListener('click', () => {
        const value = document.documentElement.dataset.theme === 'light' ? 'dark' : 'light';
        document.documentElement.dataset.theme = value;
        theme.setAttribute('aria-pressed', String(value === 'light'));
        try { localStorage.setItem('theme', value); } catch {}
    });
    jumpButtons.forEach((button) => button.addEventListener('click', () => go(Number(button.dataset.jump))));
    previous.addEventListener('click', () => go(index - 1));
    next.addEventListener('click', () => go(index + 1));
    play.addEventListener('click', () => setPlaying(!playing));
    replay.addEventListener('click', () => go(0));
    finish.addEventListener('click', async () => {
        finish.disabled = true;
        const saved = await save('complete');
        finish.disabled = false;
        if (saved) {
            completed = true;
            render();
            replay.focus();
        }
    });
    retry.addEventListener('click', async () => {
        const completing = queued?.event === 'complete';
        if (await flush() && completing) {
            completed = true;
            render();
            replay.focus();
        }
    });
    root.querySelector('.wrapped-tools a').addEventListener('click', async (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || (!saving && !queued)) return;
        event.preventDefault();
        const target = event.currentTarget.href;
        await flush();
        window.location.assign(target);
    });
    document.addEventListener('visibilitychange', schedule);
    reducedMotion.addEventListener('change', () => animateNumbers(chapters[index]));
    document.addEventListener('keydown', (event) => {
        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey
            || event.target.closest?.('input, textarea, select, [contenteditable], .wrapped-chart')) return;
        if (event.key === 'Escape' && playing) {
            setPlaying(false);
            return;
        }
        const shortcut = { ArrowLeft: index - 1, ArrowRight: index + 1, Home: 0, End: chapters.length - 1 }[event.key];
        if (shortcut !== undefined) {
            event.preventDefault();
            go(shortcut);
        }
    });
    for (const chart of root.querySelectorAll('.wrapped-chart')) {
        const detail = chart.querySelector('output');
        const bars = [...chart.querySelectorAll('[data-chart-detail]')];
        bars.forEach((bar) => {
            bar.setAttribute('aria-pressed', 'false');
            bar.addEventListener('click', () => {
                detail.textContent = bar.dataset.chartDetail;
                bars.forEach((other) => other.setAttribute('aria-pressed', String(bar === other)));
            });
        });
    }
    const exportButton = root.querySelector('[data-export]');
    if (exportButton) {
        const exportStatus = root.querySelector('[data-export-status]');
        exportButton.hidden = false;
        exportButton.addEventListener('click', async () => {
            exportButton.disabled = true;
            try {
                const data = JSON.parse(document.getElementById('wrapped-export-data').textContent);
                const image = await drawSummary(data, numbers);
                const url = URL.createObjectURL(image);
                const link = document.createElement('a');
                link.href = url;
                link.download = `cid-wrapped-${data.year}.png`;
                link.click();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
                exportStatus.textContent = 'Summary image downloaded.';
            } catch {
                exportStatus.textContent = 'The summary image couldn’t be created. Please try again.';
            } finally {
                exportButton.disabled = false;
            }
        });
    }

    render();
    void save('start');
}

async function drawSummary(data, numbers) {
    const canvas = document.createElement('canvas');
    canvas.width = 1080;
    canvas.height = 1120;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('Canvas unavailable');

    context.fillStyle = '#240b30';
    context.fillRect(0, 0, canvas.width, canvas.height);
    for (const [radius, color] of [[365, data.aura[1]], [270, data.aura[2]], [180, '#240b30'], [96, data.aura[0]]]) {
        context.fillStyle = color;
        context.beginPath();
        context.arc(1015, 180, radius, 0, 2 * Math.PI);
        context.fill();
    }
    context.fillStyle = '#240b30';
    context.fillRect(0, 45, 677, 290);
    context.fillStyle = '#fdf4e8';
    context.font = 'bold 44px Arial';
    context.fillText(data.brand, 64, 106, 605);
    context.font = 'bold 146px Arial';
    context.fillText(String(data.year), 60, 261, 600);
    context.font = '28px Arial';
    context.fillText(`Reporting cutoff ${data.cutoff}`, 67, 312, 600);
    context.fillStyle = '#240b30';
    context.fillRect(0, 445, 1080, 675);
    context.fillStyle = '#fdf4e8';
    context.font = 'bold 64px Arial';
    context.fillText(data.personality || 'Your year at a glance', 64, 520, 950);

    let y = 656;
    for (const metric of data.metrics) {
        context.font = 'bold 68px Arial';
        context.fillText(numbers.format(metric.value), 66, y, 940);
        context.font = '30px Arial';
        context.fillText(metric.label, 69, y + 38, 930);
        y += 129;
    }
    if (data.metrics.length === 0) {
        context.font = '30px Arial';
        context.fillText('Limited CRM history for this reporting period.', 67, 630, 940);
    }
    context.fillStyle = data.aura[0];
    context.fillRect(65, 1064, 950, 9);

    return new Promise((resolve, reject) => {
        canvas.toBlob((blob) => blob ? resolve(blob) : reject(new Error('PNG unavailable')), 'image/png');
    });
}
