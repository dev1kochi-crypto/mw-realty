import http from '../../api/http';
import { useConfirm } from '../../composables/useConfirm';
import { useToast } from '../../composables/useToast';
import { report } from './ads';

const plural = (n, word) => `${n} ${n === 1 ? word : `${word}s`}`;

/**
 * Right after Google Ads accounts are connected: for each one whose existing lead forms do not send their leads to the
 * CRM yet, ask whether to connect them, and only then do it (POST lead-delivery). Saying "Not now" changes nothing;
 * the same button stays in the account's Settings. Errors reading the forms are silent: connecting already succeeded.
 */
export async function offerLeadForms(ids) {
    const { confirm } = useConfirm();
    const toast = useToast();
    for (const id of [...new Set(ids.map(Number).filter(Boolean))]) {
        let res;
        try {
            res = (await http.get(`/ad-manager/accounts/${id}/lead-forms`)).data;
        } catch {
            continue;
        }
        const open = (res.forms || []).filter((f) => !f.connected);
        if (!open.length) continue;
        const names = open.slice(0, 5).map((f) => `“${f.name}”`).join(', ') + (open.length > 5 ? ` and ${open.length - 5} more` : '');
        const yes = await confirm({
            title: `Connect ${plural(open.length, 'existing lead form')}?`,
            message: `${res.account} already has ${plural(open.length, 'lead form')} in Google Ads that ${open.length === 1 ? 'does' : 'do'} not send leads to the CRM: ${names}. `
                + 'Connect them so new leads from these forms come into Leads by themselves? Their other lead delivery settings in Google Ads stay as they are.',
            confirmText: open.length === 1 ? 'Connect lead form' : 'Connect lead forms',
            cancelText: 'Not now',
            tone: 'primary',
        });
        if (!yes) {
            toast.info("No change made. You can connect them later in the account's Settings.");
            continue;
        }
        await report(http.post(`/ad-manager/accounts/${id}/lead-delivery`), toast).catch(() => {});
    }
}
