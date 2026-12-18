import { reactive } from 'vue';
import http, { errorMessage } from '../../api/http';
import router from '../../router';

/**
 * Sign in to an ad platform: the platform's sign-in opens in a popup window; when it ends, that
 * popup (sign-in-done.blade.php) tells this tab where the result is (the platform page, the account
 * picker or the account) and closes, and this tab goes there. If the browser blocks the popup, an
 * error asks to allow pop-ups.
 * Microsoft Advertising users sign in with a Microsoft or a Google login: when the server offers
 * both, `askVia` opens the choice (MsSignInDialog) first.
 *
 *   const { connect, state } = useAdsConnect();
 *   connect('google');                 // new accounts
 *   connect('meta', { account: 12 });  // reconnect that account
 */
const WINDOW = 'crm-ads-connect';
const state = reactive({ busy: false, error: '', askVia: null }); // askVia: { account } while the Microsoft choice is open

let listening = false;
function listen() {
    if (listening || !('BroadcastChannel' in window)) return;
    listening = true;
    new BroadcastChannel(WINDOW).onmessage = (e) => {
        const path = String(e.data?.path || '');
        if (!path.startsWith('ad-manager/')) return; // only Ads results
        state.busy = false;
        router.push(`/${path}`);
    };
}

/**
 * Opens the sign-in in a centred popup window now (inside the click, so the browser doesn't block it),
 * like Integrations › Facebook Lead Ads.
 */
function openTab() {
    const w = 600;
    const h = 720;
    const left = window.screenX + Math.max(0, (window.outerWidth - w) / 2);
    const top = window.screenY + Math.max(0, (window.outerHeight - h) / 2);
    const tab = window.open('', WINDOW, `width=${w},height=${h},left=${left},top=${top},scrollbars=yes`);
    if (tab) {
        try {
            tab.document.title = 'Connecting…';
            tab.document.body.innerHTML = '<p style="font-family:system-ui,sans-serif;text-align:center;margin-top:40vh;color:#555">Opening the sign-in…</p>';
        } catch (e) { /* already on the platform's site */ }
    }
    return tab;
}

export function useAdsConnect() {
    listen();

    function connect(provider, { account = null, via = null } = {}) {
        state.busy = true;
        state.error = '';
        const win = openTab();
        return http.get(`/ad-manager/platform/${provider}/connect`, { params: { account: account || undefined, via: via || undefined } })
            .then((res) => {
                if (res.data.choose_via) {
                    win?.close();
                    state.askVia = { account };
                    state.busy = false;
                    return;
                }
                if (win && !win.closed) {
                    win.location.href = res.data.url;
                    win.focus();
                    state.busy = false;
                } else {
                    state.error = 'Your browser blocked the sign-in window. Allow pop-ups for this site, then click Connect again.';
                    state.busy = false;
                }
            })
            .catch((e) => {
                win?.close();
                state.error = errorMessage(e);
                state.busy = false;
            });
    }

    function chooseVia(via) {
        const account = state.askVia?.account;
        state.askVia = null;
        return connect('microsoft', { account, via });
    }

    return { connect, chooseVia, state };
}
