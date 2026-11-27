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
    const error = document.querySelector('[data-festival-stream-error]');
    let hls = null;
    let heartbeatTimer = null;
    let countdownTimer = null;
    let stopped = false;

    const stopPlayback = () => {
        if (stopped) {
            return;
        }

        stopped = true;
        if (heartbeatTimer) {
            window.clearInterval(heartbeatTimer);
        }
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

    if (heartbeatUrl) {
        const heartbeat = async () => {
            try {
                const response = await fetch(heartbeatUrl, { credentials: 'same-origin', cache: 'no-store' });
                if (!response.ok) {
                    throw new Error('Festival stream authorization expired.');
                }
                const playbackOpen = response.headers.get('X-Festival-Stream-Open');
                if ((waiting && playbackOpen === '1') || (player && playbackOpen === '0')) {
                    stopPlayback();
                    window.location.reload();
                }
            } catch {
                stopPlayback();
            }
        };
        heartbeat();
        heartbeatTimer = window.setInterval(heartbeat, 30000);
    }
}
