/*
 * Dashboard auto-refresh. Every figure is read from the database each time the page loads, so a
 * sale recorded on another device (the computer or a phone) shows here after a refresh. The page
 * refreshes by itself:
 *   - every data-refresh-seconds (2 minutes) while it is on screen, unless the owner is busy on it
 *     (typing, a chart tip or table open, a dialog shown, or scrolled in the last 20 seconds);
 *   - when the owner comes back to it (switching back to the app or tab) after a minute away.
 * Nothing refreshes while offline: the page says so instead (see app.js).
 */
(() => {
    'use strict';

    const bar = document.querySelector('[data-refresh]');
    if (!bar) {
        return;
    }
    const every = Math.max(30, Number(bar.dataset.refreshSeconds) || 120) * 1000;
    let lastActivity = Date.now();
    let hiddenAt = null;

    const busy = () => {
        const active = document.activeElement;
        return (active && active.matches('input, select, textarea'))
            || document.querySelector('dialog[open], details.chart-table[open]') !== null
            || Date.now() - lastActivity < 20000;
    };
    const refresh = () => {
        if (navigator.onLine === false) {
            return;
        }
        bar.classList.add('is-refreshing');
        window.location.reload();
    };

    ['scroll', 'touchstart', 'keydown', 'pointerdown'].forEach((type) => {
        window.addEventListener(type, () => { lastActivity = Date.now(); }, { passive: true });
    });

    window.setInterval(() => {
        if (document.visibilityState === 'visible' && !busy()) {
            refresh();
        }
    }, every);

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            hiddenAt = Date.now();
        } else if (hiddenAt !== null && Date.now() - hiddenAt > 60000) {
            refresh();
        }
    });

    // "Back" to the dashboard from another page can show an old copy kept by the browser: reload it.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            refresh();
        }
    });
})();
