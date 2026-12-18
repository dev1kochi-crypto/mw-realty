import { reactive } from 'vue';
import http, { errorMessage } from '../../api/http';

/**
 * Sign in to an ad platform (LeadSnap's /ads/connect/{provider}): asks the API for the platform's OAuth
 * address and goes there in this tab; the platform comes back to the CRM (one platform page, the
 * account picker, or the account itself). Microsoft Advertising users sign in with a Microsoft or a
 * Google login: when the server offers both, `askVia` opens the choice (MsSignInDialog) first.
 *
 *   const { connect, state } = useAdsConnect();
 *   connect('google');                 // new accounts
 *   connect('meta', { account: 12 });  // reconnect that account
 */
const state = reactive({ busy: false, error: '', askVia: null }); // askVia: { account } while the Microsoft choice is open

export function useAdsConnect() {
    function connect(provider, { account = null, via = null } = {}) {
        state.busy = true;
        state.error = '';
        return http.get(`/ad-manager/platform/${provider}/connect`, { params: { account: account || undefined, via: via || undefined } })
            .then((res) => {
                if (res.data.choose_via) {
                    state.askVia = { account };
                    state.busy = false;
                    return;
                }
                window.location.href = res.data.url;
            })
            .catch((e) => {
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
