import Hls from 'hls.js';

export function initFestivalStreamPlayer() {
    const player = document.querySelector('[data-festival-stream-player]');
    const waiting = document.querySelector('[data-festival-stream-waiting]');
    const stream = player ?? waiting;

    if (!(stream instanceof HTMLElement)) {
        return;
    }

    const playlistUrl = stream.dataset.playlistUrl;
    const heartbeatUrl = stream.dataset.heartbeatUrl;
    const refreshUrl = stream.dataset.refreshUrl;
    const error = document.querySelector('[data-festival-stream-error]');
    let hls = null;
    let heartbeatTimer = null;
    let countdownTimer = null;
    let stopped = false;
    let awaitingVerification = false;

    const stopPlayback = () => {
        if (heartbeatTimer) {
            window.clearTimeout(heartbeatTimer);
            heartbeatTimer = null;
        }
        if (stopped) {
            return;
        }

        stopped = true;
        if (countdownTimer) {
            window.clearInterval(countdownTimer);
        }
        hls?.destroy();
        if (player instanceof HTMLVideoElement) {
            player.pause();
            player.removeAttribute('src');
            player.load();
        } else if (player instanceof HTMLIFrameElement) {
            player.removeAttribute('src');
        }
        error?.classList.remove('hidden');
    };

    const countdown = waiting?.querySelector('[data-festival-stream-countdown]');
    const startsAt = Date.parse(countdown?.dataset.startsAt ?? '');
    if (countdown && Number.isFinite(startsAt)) {
        const updateCountdown = () => {
            const remaining = Math.max(0, Math.ceil((startsAt - Date.now()) / 1000));
            countdown.textContent = [Math.floor(remaining / 3600), Math.floor((remaining % 3600) / 60), remaining % 60]
                .map((value) => String(value).padStart(2, '0')).join(':');
            if (remaining === 0) {
                waiting.querySelector('[data-festival-stream-countdown-panel]').hidden = true;
                waiting.querySelector('[data-festival-stream-waiting-message]').hidden = false;
                window.clearInterval(countdownTimer);
            }
        };
        countdownTimer = window.setInterval(updateCountdown, 1000);
        updateCountdown();
    }

    if (player instanceof HTMLVideoElement) {
        if (!playlistUrl) {
            stopPlayback();
        } else if (player.canPlayType('application/vnd.apple.mpegurl')) {
            player.src = playlistUrl;
        } else if (Hls.isSupported()) {
            hls = new Hls({
                enableWorker: true,
                liveSyncDurationCount: 6,
                liveMaxLatencyDurationCount: 9,
                maxLiveSyncPlaybackRate: 1.2,
            });
            hls.loadSource(playlistUrl);
            hls.attachMedia(player);
            hls.on(Hls.Events.ERROR, (_event, data) => {
                if (data.fatal) {
                    stopPlayback();
                }
            });
        } else {
            stopPlayback();
        }
    }

    if (heartbeatUrl && !stopped) {
        let inFlight = false;
        let failures = 0;
        let lastVerifiedAt = Date.now();

        const reconnect = () => {
            awaitingVerification = false;
            stopPlayback();
            if (!refreshUrl) {
                return;
            }

            try {
                const key = `festival-stream-reconnect:${window.location.pathname}`;
                const lastAttempt = Number(window.sessionStorage.getItem(key));
                if (lastAttempt && Date.now() - lastAttempt < 60000) {
                    return;
                }
                window.sessionStorage.setItem(key, String(Date.now()));
            } catch {
                return;
            }

            window.location.replace(refreshUrl);
        };

        const heartbeat = async () => {
            if (inFlight || (stopped && !awaitingVerification)) {
                return;
            }

            inFlight = true;
            window.clearTimeout(heartbeatTimer);
            heartbeatTimer = null;
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 10000);
            let nextDelay = 30000;

            try {
                const response = await fetch(heartbeatUrl, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: controller.signal,
                });
                if (response.status === 401 || response.status === 403) {
                    reconnect();
                    return;
                }
                if (response.status === 429 || response.status >= 500) {
                    throw new Error('Festival stream authorization temporarily unavailable.');
                }
                if (!response.ok) {
                    awaitingVerification = false;
                    stopPlayback();
                    return;
                }

                const playbackOpen = response.headers.get('X-Festival-Stream-Open');
                if (response.status !== 204 || !['0', '1'].includes(playbackOpen)) {
                    throw new Error('Festival stream authorization response was invalid.');
                }

                failures = 0;
                lastVerifiedAt = Date.now();
                if (awaitingVerification || (waiting && playbackOpen === '1') || (player && playbackOpen === '0')) {
                    awaitingVerification = false;
                    stopPlayback();
                    window.location.reload();
                }
            } catch {
                failures += 1;
                nextDelay = Math.min(30000, 5000 * (2 ** Math.min(failures - 1, 3)));
                if (Date.now() - lastVerifiedAt >= 180000) {
                    awaitingVerification = true;
                    stopPlayback();
                }
            } finally {
                window.clearTimeout(timeout);
                inFlight = false;
                if (!stopped || awaitingVerification) {
                    heartbeatTimer = window.setTimeout(heartbeat, nextDelay);
                }
            }
        };

        window.addEventListener('online', heartbeat);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                heartbeat();
            }
        });
        heartbeat();
    }
}
