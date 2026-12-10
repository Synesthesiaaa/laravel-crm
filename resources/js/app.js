import './bootstrap';
import './components';
import './user-import-panel';
import './vicidial-session';
import './widgets/workspace';
import './phone-widget';
import './quick-form-widget';
import './soft-navigate';
import './form-visibility';
import './admin-dashboard-layout';
import './admin-telephony-diagnostics';
import './telephony-media-path';
import './call-history';
import TelephonyCore from './telephony-core';
import { shouldReleaseWrapupForVicidialDisposition } from './agent-vicidial-events';
import { readRecentSearches, readSidebarCollapsed, saveRecentSearches, saveSidebarCollapsed } from './preferences-storage';

window.AgentVicidialEvents = {
    ...(window.AgentVicidialEvents || {}),
    shouldReleaseWrapupForVicidialDisposition,
};

function reportClientWarning(error, context) {
    if (window.axios?.isCancel?.(error) || error?.__crmPollBackoff) {
        return;
    }

    console.warn(`[CRM] ${context}`, error);
}

// Make ApexCharts available for dynamic import in views
window.ApexChartsLoader = () => import('apexcharts').then(m => m.default);
window.crmCaptureReport = (report, format) => import('./reports/capture').then(({ captureReport }) => captureReport(report, format));

const crmChartGroups = new Map();

function destroyChart(chart) {
    if (!chart) {
        return;
    }

    try {
        chart.destroy();
    } catch (_) {
        /* noop */
    }
}

function getChartGroup(name) {
    const key = String(name || 'default');
    if (!crmChartGroups.has(key)) {
        crmChartGroups.set(key, new Map());
    }

    return crmChartGroups.get(key);
}

window.crmCharts = {
    register(group, key, chart) {
        const groupKey = String(group || 'default');
        const itemKey = String(key || '');
        if (!itemKey || !chart) {
            return chart;
        }

        const chartGroup = getChartGroup(groupKey);
        const existing = chartGroup.get(itemKey);
        if (existing && existing !== chart) {
            destroyChart(existing);
        }
        chartGroup.set(itemKey, chart);

        return chart;
    },
    destroyGroup(group) {
        const chartGroup = crmChartGroups.get(String(group || 'default'));
        if (!chartGroup) {
            return;
        }

        chartGroup.forEach((chart) => destroyChart(chart));
        chartGroup.clear();
    },
    destroyAll() {
        crmChartGroups.forEach((chartGroup) => {
            chartGroup.forEach((chart) => destroyChart(chart));
            chartGroup.clear();
        });
    },
    resizeGroup(group) {
        const chartGroup = crmChartGroups.get(String(group || 'default'));
        if (!chartGroup) {
            return;
        }

        chartGroup.forEach((chart) => {
            try {
                chart.resize();
            } catch (_) {
                /* noop */
            }
        });
    },
};

// Update presentation without replacing series, filters, or chart lifecycle handlers.
new MutationObserver(() => {
    const isDark = document.documentElement.dataset.theme !== 'light';
    const tokens = getComputedStyle(document.documentElement);
    const text = tokens.getPropertyValue('--color-on-surface-muted').trim();
    const border = tokens.getPropertyValue('--color-border').trim();
    crmChartGroups.forEach((charts) => charts.forEach((chart) => {
        Promise.resolve(chart.updateOptions({
            chart: { foreColor: text },
            theme: { mode: isDark ? 'dark' : 'light' },
            tooltip: { theme: isDark ? 'dark' : 'light' },
            grid: { borderColor: border },
            xaxis: { labels: { style: { colors: text } } },
            yaxis: { labels: { style: { colors: text } } },
            legend: { labels: { colors: text } },
        }, false, false)).catch((error) => reportClientWarning(error, 'Chart theme update'));
    }));
}).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

/** ApexCharts need a resize after layout is stable (full page load, sidebar transition, soft-nav). */
window.resizeCrmDashboardCharts = function resizeCrmDashboardCharts() {
    window.crmCharts?.resizeGroup?.('dashboard');
};

function scheduleDashboardChartResize() {
    requestAnimationFrame(() => requestAnimationFrame(() => {
        window.resizeCrmDashboardCharts();
    }));
}

// Full page load (e.g. redirect after login): layout/fonts may settle after first chart render
window.addEventListener('load', () => {
    scheduleDashboardChartResize();
});

// After soft-nav layout settles
window.addEventListener('soft-navigate', () => {
    scheduleDashboardChartResize();
});

import Alpine from 'alpinejs';
import focus from '@alpinejs/focus';
import collapse from '@alpinejs/collapse';
import intersect from '@alpinejs/intersect';
import './attendance-status';
import './attendance-realtime';

const TELEPHONY_POLL_ENDPOINTS = [
    '/api/notifications',
    '/api/notifications/summary',
    '/api/call/status',
    '/api/vicidial/session/status',
    '/api/vicidial/session/local-status',
    '/api/sip/credentials',
    '/api/supervisor/agents',
    '/api/telephony/active-lead',
];
const telephonyPollBackoffUntil = new Map();

function resolvePollEndpoint(url) {
    if (!url) return null;

    try {
        const pathname = new URL(url, window.location.origin).pathname;
        return TELEPHONY_POLL_ENDPOINTS.find((endpoint) => pathname.startsWith(endpoint)) || null;
    } catch {
        return null;
    }
}

function parseRetryAfterMs(value) {
    if (!value) return 5000;

    const seconds = Number(value);
    if (Number.isFinite(seconds) && seconds > 0) {
        return Math.max(1000, seconds * 1000);
    }

    const timestamp = Date.parse(String(value));
    if (Number.isFinite(timestamp)) {
        return Math.max(1000, timestamp - Date.now());
    }

    return 5000;
}

window.crmPollBackoff = {
    remainingMs(url) {
        const endpoint = resolvePollEndpoint(url);
        if (!endpoint) return 0;
        const until = telephonyPollBackoffUntil.get(endpoint) || 0;

        return Math.max(0, until - Date.now());
    },
};

window.axios.interceptors.request.use((config) => {
    const endpoint = resolvePollEndpoint(config?.url);
    if (endpoint && String(config?.method || 'get').toLowerCase() === 'get') {
        const remainingMs = window.crmPollBackoff.remainingMs(config.url);
        if (remainingMs > 0) {
            const canceled = new window.axios.CanceledError(`Backoff active for ${endpoint}`);
            canceled.__crmPollBackoff = true;
            canceled.__crmBackoffMs = remainingMs;

            return Promise.reject(canceled);
        }
    }

    return config;
});

window.axios.interceptors.response.use(undefined, (error) => {
    const status = error?.response?.status;
    const endpoint = resolvePollEndpoint(error?.config?.url);
    const method = String(error?.config?.method || 'get').toLowerCase();
    if (status === 429 && endpoint && method === 'get') {
        const retryAfter = error?.response?.headers?.['retry-after'];
        const waitMs = Math.min(60000, parseRetryAfterMs(retryAfter));
        telephonyPollBackoffUntil.set(endpoint, Date.now() + waitMs);
    }

    return Promise.reject(error);
});

Alpine.plugin(focus);
Alpine.plugin(collapse);
Alpine.plugin(intersect);

// Global toast store (optional title = small label above message, e.g. flash category)
Alpine.store('toast', {
    items: [],
    add(type, message, duration = 4000, title = null) {
        const id = Date.now() + Math.random();
        this.items.push({ id, type, message, title: title || null });
        if (duration > 0) {
            setTimeout(() => this.remove(id), duration);
        }
        return id;
    },
    remove(id) {
        this.items = this.items.filter(t => t.id !== id);
    },
    success(msg, duration = 4000, title = null) { return this.add('success', msg, duration, title); },
    error(msg, duration = 5000, title = null) { return this.add('error', msg, duration, title); },
    warning(msg, duration = 4500, title = null) { return this.add('warning', msg, duration, title); },
    info(msg, duration = 4000, title = null) { return this.add('info', msg, duration, title); },
});

// Global modal store
Alpine.store('modal', {
    open: null,
    data: {},
    show(name, data = {}) { this.open = name; this.data = data; },
    hide()                { this.open = null; this.data = {}; },
    is(name)              { return this.open === name; },
});

// Global confirm dialog store
Alpine.store('confirm', {
    visible: false,
    title: '',
    message: '',
    confirmText: 'Confirm',
    cancelText: 'Cancel',
    variant: 'danger',
    _resolve: null,
    ask(title, message, opts = {}) {
        this.title       = title;
        this.message     = message;
        this.confirmText = opts.confirmText ?? 'Confirm';
        this.cancelText  = opts.cancelText  ?? 'Cancel';
        this.variant     = opts.variant     ?? 'danger';
        this.visible     = true;
        return new Promise(resolve => { this._resolve = resolve; });
    },
    accept()  { this.visible = false; this._resolve?.(true);  this._resolve = null; },
    decline() { this.visible = false; this._resolve?.(false); this._resolve = null; },
});

// Global search store
Alpine.store('search', {
    open: false,
    query: '',
    results: [],
    loading: false,
    recent: readRecentSearches(),
    toggle() { this.open = !this.open; if (!this.open) { this.query = ''; this.results = []; } },
    close()  { this.open = false; this.query = ''; this.results = []; },
    addRecent(q) {
        if (!q.trim()) return;
        this.recent = [q, ...this.recent.filter(r => r !== q)].slice(0, 6);
        saveRecentSearches(this.recent);
    },
});

// Global sidebar store
Alpine.store('sidebar', {
    collapsed: readSidebarCollapsed(),
    mobileOpen: false,
    toggle() {
        this.collapsed = !this.collapsed;
        saveSidebarCollapsed(this.collapsed);
    },
    openMobile()  { this.mobileOpen = true; },
    closeMobile(restoreFocus = false) {
        this.mobileOpen = false;
        if (restoreFocus) requestAnimationFrame(() => document.querySelector('[aria-label="Open navigation"]')?.focus());
    },
});

// Global call status store (telephony)
Alpine.store('call', {
    state: 'idle', // idle | ringing | connected | hold | wrapup
    sessionId: null,
    leadId: null,
    number: '',
    duration: 0,
    timer: null,
    transferState: 'idle',
    recording: false,
    inbound: false,
    muted: false,

    startTimer() {
        this.duration = 0;
        clearInterval(this.timer);
        this.timer = setInterval(() => this.duration++, 1000);
    },
    stopTimer() { clearInterval(this.timer); this.timer = null; this.duration = 0; },
    setSessionId(id) { this.sessionId = id; },
    setLeadId(id) { this.leadId = id; },
    formattedDuration() {
        const m = String(Math.floor(this.duration / 60)).padStart(2, '0');
        const s = String(this.duration % 60).padStart(2, '0');
        return `${m}:${s}`;
    },

    // ── WebRTC delegation ──────────────────────────────────────────────────
    async hangupWebRTC(options = {}) {
        await window.TelephonyCore?.hangup(options);
    },
    toggleMuteWebRTC() {
        this.muted = !this.muted;
        if (this.muted) {
            window.TelephonyCore?.mute();
        } else {
            window.TelephonyCore?.unmute();
        }
    },
    async toggleHoldWebRTC() {
        if (this.state === 'hold') {
            await window.TelephonyCore?.unhold();

            return;
        }

        await window.TelephonyCore?.hold();
    },
});

// WebSocket connection health store
Alpine.store('ws', {
    state: 'connecting', // connected | connecting | disconnected | unavailable | failed
    get isConnected() { return this.state === 'connected'; },
    get isDisconnected() { return ['disconnected', 'unavailable', 'failed'].includes(this.state); },
    dismissed: false,
    dismiss() { this.dismissed = true; },
});

// Global VICIdial session store
// loggedIn is true ONLY for statuses that represent a fully usable telephony session.
// Transitional values (login_pending, ready_partial) must NOT enable dial/pause actions.
const VICI_USABLE_STATUSES = ['ready', 'paused', 'in_call'];

Alpine.store('vicidial', {
    loggedIn: false,
    status: 'logged_out',
    pauseCode: '',
    queueCount: 0,
    campaign: '',
    blended: true,
    /** Space/comma-separated in-groups string (shared with phone widget + ingroup panel) */
    ingroupsRaw: '',
    ingroups: [],
    lastSyncAt: null,
    async sync(campaign = null, options = {}) {
        try {
            const params = campaign ? { campaign } : {};
            const endpoint = options.remote === true
                ? '/api/vicidial/session/status'
                : '/api/vicidial/session/local-status';
            const { data } = await window.axios.get(endpoint, { params });
            const session = data.local_session || {};
            const queue = data.queue?.data?.count ?? 0;
            const s = session.session_status || 'logged_out';
            // Only set loggedIn for statuses where the agent is truly functional.
            this.loggedIn = VICI_USABLE_STATUSES.includes(s);
            this.status = s;
            this.pauseCode = session.pause_code || '';
            this.queueCount = Number(queue) || 0;
            this.campaign = session.campaign_code || campaign || this.campaign;
            this.blended = typeof session.blended === 'boolean' ? session.blended : this.blended;
            const choices = (session.ingroup_choices || '').trim();
            this.ingroups = choices ? choices.split(/\s+/) : [];
            if (choices) {
                this.ingroupsRaw = choices;
            }
            this.lastSyncAt = new Date().toISOString();
            return data;
        } catch (error) {
            reportClientWarning(error, 'Unable to sync VICIdial session status.');
            // silent: UI falls back to local values
            return null;
        }
    },
});

window.Alpine = Alpine;
window.TelephonyCore = TelephonyCore;

/**
 * Graceful logout: do bounded browser cleanup, blank the session iframe, then
 * submit the real logout form without waiting on external telephony APIs.
 *
 * Exposed on window so the header dropdown can call it from `@submit.prevent`
 * without a 15-line inline arrow function.
 */
let crmLogoutInProgress = false;

window.crmGracefulLogout = async function () {
    if (crmLogoutInProgress) {
        return;
    }

    crmLogoutInProgress = true;
    window.crmClearFormDrafts?.();

    const withTimeout = (promise, milliseconds) => Promise.race([
        promise,
        new Promise((resolve) => setTimeout(resolve, milliseconds)),
    ]);

    try {
        const call = Alpine.store('call');
        if (call.state !== 'idle' && call.sessionId) {
            try {
                await withTimeout(
                    window.axios.post('/api/call/hangup', { session_id: call.sessionId }, { timeout: 750 }),
                    750,
                );
            } catch (error) {
                reportClientWarning(error, 'Unable to hang up active call during logout cleanup.');
            }
        }
        call.state = 'idle';
        call.sessionId = null;
        call.leadId = null;
        call.stopTimer();

        if (window.TelephonyCore && window.TelephonyMediaPath?.shouldDestroySip?.() === true) {
            try {
                await withTimeout(window.TelephonyCore.destroy(), 750);
            } catch (error) {
                reportClientWarning(error, 'Unable to destroy telephony client during logout cleanup.');
            }
        }

        const frame = document.getElementById('vici-session-frame');
        if (frame) {
            frame.onload = null;
            frame.onerror = null;
            frame.src = 'about:blank';
        }
    } finally {
        const form = document.getElementById('logout-form');
        if (form) {
            HTMLFormElement.prototype.submit.call(form);
        } else {
            window.location.href = '/';
        }
    }
};

Alpine.start();

window.crmUiRuntime = {
    ready: true,
    alpine: window.Alpine === Alpine,
    softNavigation: typeof window.crmSoftNav?.register === 'function',
};
document.documentElement.dataset.crmUiReady = 'true';

// Global keyboard shortcuts
document.addEventListener('keydown', (e) => {
    // Cmd+K / Ctrl+K → open global search
    if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
        e.preventDefault();
        Alpine.store('search').toggle();
    }
    // Escape → close search
    if (e.key === 'Escape') {
        Alpine.store('search').close();
    }

    // Telephony shortcuts belong to the Agent Screen only. Keep native browser
    // shortcuts available elsewhere and while the agent is editing a field.
    const shortcutTarget = e.target instanceof Element ? e.target : null;
    const isEditing = shortcutTarget?.closest(
        'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"]',
    );
    const agentScreenActive = Boolean(document.querySelector('[data-agent-screen]'));

    if (agentScreenActive && !isEditing && (e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey) {
        const key = e.key.toLowerCase();
        const map = {
            d: 'telephony-shortcut-dial',
            h: 'telephony-shortcut-hangup',
            t: 'telephony-shortcut-transfer',
            r: 'telephony-shortcut-recording',
            p: 'telephony-shortcut-pause',
        };
        if (map[key]) {
            e.preventDefault();
            window.dispatchEvent(new CustomEvent(map[key]));
        }
    }
});

// Client-side error logging
window.addEventListener('error', (event) => {
    if (window.axios) {
        window.axios.post('/api/client-errors', {
            error_type: 'javascript_error',
            line: event.lineno,
            column: event.colno,
        }, { timeout: 5000 }).catch((error) => {
            reportClientWarning(error, 'Unable to submit client error report.');
        });
    }
});
import './email-template-editor';
import './email-campaign-management';
