(() => {
    'use strict';

    const {activityUrl, loginUrl} = document.body.dataset;
    if (!activityUrl || !loginUrl) return;

    const idleLimit = 30 * 60 * 1000;
    const heartbeatInterval = 5 * 60 * 1000;
    let lastActivity = Date.now();
    let lastHeartbeat = Date.now();
    let pending = false;

    const recordActivity = () => { lastActivity = Date.now(); };
    ['pointerdown', 'keydown', 'input', 'touchstart', 'scroll'].forEach(name => {
        window.addEventListener(name, recordActivity, {passive: true});
    });

    const check = async () => {
        const now = Date.now();
        if (now - lastActivity >= idleLimit) {
            window.location.replace(loginUrl);
            return;
        }
        if (pending || document.hidden || now - lastActivity > 60000 || now - lastHeartbeat < heartbeatInterval) return;

        pending = true;
        try {
            const response = await fetch(activityUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
            });
            if (!response.ok) {
                window.location.replace(loginUrl);
                return;
            }
            lastHeartbeat = Date.now();
        } catch {
            // Keep the local deadline; the next check can retry.
        } finally {
            pending = false;
        }
    };

    window.setInterval(check, 15000);
    window.addEventListener('pagehide', () => { document.body.hidden = true; });
    window.addEventListener('pageshow', event => {
        if (event.persisted) window.location.reload();
    });
})();
