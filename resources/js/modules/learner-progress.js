import bootCharts from './charts.js';

const REFRESH_INTERVAL = 5000;

export default function boot() {
    const progress = document.querySelector('[data-learner-progress]');
    if (!progress) return;

    let previous = progress.innerHTML.trim();
    let refreshing = false;

    async function refresh() {
        if (refreshing || document.hidden) return;

        refreshing = true;
        try {
            const response = await fetch(window.location.href, {
                cache: 'no-store',
                headers: { 'X-Learner-Progress': '1' },
                signal: AbortSignal.timeout(10000),
            });
            if (!response.ok || response.headers.get('X-Learner-Progress') !== '1') return;

            const markup = (await response.text()).trim();
            if (markup !== previous) {
                const active = progress.contains(document.activeElement) ? document.activeElement : null;
                const href = active?.getAttribute('href');
                const chartLabel = active?.matches('[data-chart-plot]')
                    ? active.getAttribute('aria-label')
                    : null;

                progress.innerHTML = markup;
                previous = markup;
                bootCharts(progress);

                if (href) progress.querySelector(`a[href="${CSS.escape(href)}"]`)?.focus({ preventScroll: true });
                if (chartLabel) progress.querySelector(`[data-chart-plot][aria-label="${CSS.escape(chartLabel)}"]`)?.focus({ preventScroll: true });
            }
        } catch {
            // Keep the current progress visible and try again on the next refresh.
        } finally {
            refreshing = false;
        }
    }

    window.setInterval(refresh, REFRESH_INTERVAL);
    document.addEventListener('visibilitychange', refresh);
}
