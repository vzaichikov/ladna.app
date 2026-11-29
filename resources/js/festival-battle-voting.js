import { createIcons, icons } from 'lucide';

function formState(form) {
    return [form.dataset.matchId, form.dataset.entryAId, form.dataset.entryBId, form.dataset.serverVote].join(':');
}

function listState(root) {
    return [root.dataset.manualControl, ...[...root.querySelectorAll('[data-battle-vote-form]')]
        .map(form => [formState(form), form.dataset.roundNumber, form.dataset.roundFinal].join(':'))].join('|');
}

function initBattleVoting(root) {
    if (root.dataset.battleVotingReady === 'true') return;
    root.dataset.battleVotingReady = 'true';
    let timer;
    let pending = false;
    let submitting = false;
    let controller;

    const stop = () => {
        window.clearTimeout(timer);
        controller?.abort();
        document.removeEventListener('visibilitychange', visible);
    };

    const schedule = () => {
        if (root.isConnected && !submitting) timer = window.setTimeout(refresh, 5000);
        else stop();
    };

    const visible = () => {
        if (!document.hidden && !pending && !submitting) {
            window.clearTimeout(timer);
            refresh();
        }
    };

    async function refresh() {
        if (!root.isConnected || submitting) {
            stop();
            return;
        }
        if (pending) return;
        if (document.hidden) {
            schedule();
            return;
        }
        pending = true;
        controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(root.dataset.refreshUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok || response.redirected) throw new Error('Refresh failed');
            const template = document.createElement('template');
            template.innerHTML = (await response.text()).trim();
            const replacement = template.content.querySelector('[data-festival-battle-voting]');
            if (!replacement) throw new Error('Missing battle list');
            if (submitting || !root.isConnected) return;

            if (listState(root) === listState(replacement)) {
                root.querySelector('[data-battle-refresh-error]').hidden = true;
                return;
            }

            const focused = document.activeElement;
            let focusTarget;
            for (const form of root.querySelectorAll('[data-battle-vote-form]')) {
                const next = [...replacement.querySelectorAll('[data-battle-vote-form]')]
                    .find(candidate => formState(candidate) === formState(form));
                if (!next) continue;
                const selected = form.querySelector('input[name="selected_entry_id"]:checked');
                for (const radio of next.querySelectorAll('input[name="selected_entry_id"]')) {
                    radio.checked = radio.value === selected?.value;
                    if (focused?.matches('input[name="selected_entry_id"]') && form.contains(focused) && radio.value === focused.value) focusTarget = radio;
                }
                if (focused?.matches('button[type="submit"]') && form.contains(focused)) focusTarget = next.querySelector('button[type="submit"]');
            }
            stop();
            root.replaceWith(replacement);
            createIcons({ icons, root: replacement });
            initBattleVoting(replacement);
            focusTarget?.focus({ preventScroll: true });
        } catch {
            if (!submitting && root.isConnected) root.querySelector('[data-battle-refresh-error]').hidden = false;
        } finally {
            window.clearTimeout(timeout);
            pending = false;
            if (root.isConnected) schedule();
        }
    }

    root.addEventListener('submit', () => {
        submitting = true;
        stop();
    });
    document.addEventListener('visibilitychange', visible);
    schedule();
}

export function initFestivalBattleVoting() {
    document.querySelectorAll('[data-festival-battle-voting]').forEach(initBattleVoting);
}
