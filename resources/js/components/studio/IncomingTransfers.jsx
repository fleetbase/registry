import { useState } from 'react';
import { router } from '@inertiajs/react';
import Dialog from '../Dialog';
import Icon from '../Icon';
import { useToast } from '../Toasts';
import { Note } from '../Ui';
import { api } from '../../lib/api';
import { shortDate } from '../../lib/format';
import { acceptConsequences } from './transfers';

/**
 * Studio home: listings offered to an organization the account owns or administers, each with
 * Accept (after a confirmation that says what changes) and Decline.
 */
export default function IncomingTransfers({ transfers = [] }) {
    const toast = useToast();
    const incoming = transfers.filter((transfer) => transfer.can_accept);
    const [accepting, setAccepting] = useState(null);
    const [keepPublishers, setKeepPublishers] = useState(false);
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);

    if (!incoming.length) {
        return null;
    }

    function open(transfer) {
        setKeepPublishers(false);
        setError(null);
        setAccepting(transfer);
    }

    async function accept() {
        const transfer = accepting;
        setBusy(transfer.id);
        setError(null);
        try {
            await api.post(`/publisher/transfers/${transfer.id}/accept`, { keep_trusted_publishers: keepPublishers });
            toast(`${transfer.extension?.name} now belongs to ${transfer.to?.name}.`);
            setAccepting(null);
            router.reload();
        } catch (e) {
            setError(e.field?.('extension') ?? e.field?.('organization') ?? e.message);
        } finally {
            setBusy(null);
        }
    }

    async function decline(transfer) {
        setBusy(transfer.id);
        try {
            await api.post(`/publisher/transfers/${transfer.id}/decline`, {});
            toast(`You declined ${transfer.extension?.name}.`);
            router.reload();
        } catch (e) {
            toast(e.message, { type: 'error' });
        } finally {
            setBusy(null);
        }
    }

    const publishers = accepting?.trusted_publishers ?? [];

    return (
        <section className="stack" aria-label="Transfer offers" data-incoming-transfers>
            {incoming.map((transfer) => (
                <Note key={transfer.id} tone="you" icon="arrowRight" data-incoming-transfer={transfer.id}>
                    <div className="row wrapflex between" style={{ gap: 12 }}>
                        <div className="col" style={{ gap: 4, minWidth: 0 }}>
                            <strong>
                                {transfer.from?.name} wants to transfer {transfer.extension?.name} to {transfer.to?.name}
                            </strong>
                            <span className="small">
                                {transfer.by_staff ? 'Offered by Fleetbase staff. ' : ''}
                                If you accept, {transfer.to?.name} owns and publishes it.
                                {transfer.expires_at ? ` The offer expires on ${shortDate(transfer.expires_at)}.` : ''}
                            </span>
                            {transfer.note && <span className="small muted">Note: {transfer.note}</span>}
                        </div>
                        <div className="row" style={{ gap: 8 }}>
                            <button type="button" className="btn btn-sm" onClick={() => decline(transfer)} disabled={busy === transfer.id} aria-label={`Decline ${transfer.extension?.name}`}>
                                Decline
                            </button>
                            <button type="button" className="btn btn-sm btn-primary" onClick={() => open(transfer)} disabled={busy === transfer.id} aria-label={`Accept ${transfer.extension?.name}`}>
                                Accept…
                            </button>
                        </div>
                    </div>
                </Note>
            ))}

            <Dialog
                open={Boolean(accepting)}
                title={`Accept ${accepting?.extension?.name ?? 'this extension'}?`}
                labelledBy="accept-transfer-title"
                onClose={() => setAccepting(null)}
                footer={
                    <>
                        <button type="button" className="btn" onClick={() => setAccepting(null)}>
                            Cancel
                        </button>
                        <button type="button" className="btn btn-primary" onClick={accept} disabled={busy !== null} data-confirm-accept>
                            {busy !== null && <Icon name="spinner" spin />}
                            Accept transfer
                        </button>
                    </>
                }
            >
                {accepting && (
                    <div className="stack">
                        {error && (
                            <Note tone="fail" role="alert">
                                <span className="small">{error}</span>
                            </Note>
                        )}
                        <ul className="stack ink2" style={{ margin: 0, paddingLeft: 18 }}>
                            {acceptConsequences(accepting, { keepPublishers }).map((line) => (
                                <li key={line}>{line}</li>
                            ))}
                        </ul>
                        {publishers.length > 0 && (
                            <div className="stack" style={{ gap: 8 }}>
                                <label className="row small" style={{ gap: 8 }}>
                                    <input type="checkbox" checked={keepPublishers} onChange={(e) => setKeepPublishers(e.target.checked)} />
                                    Keep its trusted publishers
                                </label>
                                <ul className="col small muted" style={{ gap: 4, listStyle: 'none', margin: 0, padding: 0 }}>
                                    {publishers.map((publisher) => (
                                        <li key={`${publisher.repository}/${publisher.workflow}`} className="mono">
                                            {publisher.repository} · {publisher.workflow}
                                        </li>
                                    ))}
                                </ul>
                                <span className="small muted">These GitHub workflows can publish releases without a token. Keep them only if you trust the repositories.</span>
                            </div>
                        )}
                    </div>
                )}
            </Dialog>
        </section>
    );
}
