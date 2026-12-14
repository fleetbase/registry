import { useState } from 'react';
import { router } from '@inertiajs/react';
import Dialog from '../Dialog';
import Icon from '../Icon';
import { useToast } from '../Toasts';
import { Field, Note } from '../Ui';
import { api } from '../../lib/api';
import { shortDate } from '../../lib/format';
import { offerConsequences } from './transfers';

/**
 * Studio → Access: offer the listing to another organization, or follow and cancel the open
 * offer. `transfer` is `{pending, blockers, can_manage}` from the service.
 */
export default function TransferSection({ extension, transfer = null }) {
    const toast = useToast();
    const pending = transfer?.pending ?? null;
    const blockers = transfer?.blockers ?? [];
    const [form, setForm] = useState({ organization: '', keepAccess: false, note: '' });
    const [found, setFound] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [lookupError, setLookupError] = useState(null);
    const [cancelling, setCancelling] = useState(false);

    const reload = () => router.reload({ only: ['extension', 'transfer'] });
    const fieldError = (key) => error?.field?.(key) ?? null;

    // Look the organization up first, so the confirmation names it.
    async function review(event) {
        event.preventDefault();
        const value = form.organization.trim();
        if (!value || busy) {
            return;
        }
        setBusy(true);
        setError(null);
        setLookupError(null);
        try {
            setFound(await api.get(`/publisher/access/organizations/${encodeURIComponent(value)}`));
        } catch (e) {
            setLookupError(e.status === 404 ? 'No organization has that slug or ID.' : e.message);
        } finally {
            setBusy(false);
        }
    }

    async function offer() {
        setBusy(true);
        setError(null);
        try {
            const created = await api.post(`/publisher/extensions/${extension.slug}/transfer`, {
                organization: found.slug,
                keep_access: form.keepAccess,
                note: form.note.trim() || null,
            });
            toast(`${extension.name} is offered to ${created.to?.name ?? found.name}.`);
            setFound(null);
            setForm({ organization: '', keepAccess: false, note: '' });
            reload();
        } catch (e) {
            setFound(null);
            setError(e);
        } finally {
            setBusy(false);
        }
    }

    async function cancel() {
        setCancelling(true);
        try {
            await api.delete(`/publisher/extensions/${extension.slug}/transfer`);
            toast('The transfer offer is cancelled.');
            reload();
        } catch (e) {
            toast(e.message, { type: 'error' });
        } finally {
            setCancelling(false);
        }
    }

    const organizationError = lookupError ?? fieldError('organization');
    const general = error && !organizationError ? (fieldError('extension') ?? error.message) : null;

    return (
        <section id="s-transfer" className="card" aria-labelledby="h-transfer" data-transfer={pending ? 'pending' : blockers.length ? 'blocked' : 'ready'}>
            <div className="card-head">
                <div className="col" style={{ gap: 2 }}>
                    <h2 id="h-transfer" className="h3">
                        Transfer
                    </h2>
                    <span className="small muted">Move this extension to another organization</span>
                </div>
            </div>

            <div className="card-body stack">
                {pending ? (
                    <Note tone="you" data-transfer-pending>
                        <div className="col" style={{ gap: 8 }}>
                            <strong>Offered to {pending.to?.name}</strong>
                            <span className="small">
                                An owner or admin of {pending.to?.name} has to accept. Nothing changes until then.
                                {pending.expires_at ? ` The offer expires on ${shortDate(pending.expires_at)}.` : ''}
                                {pending.keep_access ? ` ${pending.from?.name} keeps access afterwards.` : ''}
                            </span>
                            {pending.note && <span className="small muted">Note: {pending.note}</span>}
                            {pending.can_cancel && (
                                <div className="row">
                                    <button type="button" className="btn btn-sm" onClick={cancel} disabled={cancelling} data-cancel-transfer>
                                        {cancelling && <Icon name="spinner" spin />}
                                        Cancel offer
                                    </button>
                                </div>
                            )}
                        </div>
                    </Note>
                ) : blockers.length ? (
                    <Note tone="info" data-transfer-blockers>
                        <div className="col" style={{ gap: 6 }}>
                            <strong>This extension can’t be transferred right now</strong>
                            <ul className="small" style={{ margin: 0, paddingLeft: 18 }}>
                                {blockers.map((line) => (
                                    <li key={line}>{line}</li>
                                ))}
                            </ul>
                        </div>
                    </Note>
                ) : (
                    <form className="stack" onSubmit={review} noValidate aria-label="Transfer this extension" data-transfer-form>
                        {general && (
                            <Note tone="fail" role="alert">
                                <span className="small">{general}</span>
                            </Note>
                        )}
                        <div className="grid2">
                            <Field label="New owner" help="The organization’s slug or ID. It has to accept the offer." error={organizationError}>
                                {(id, aria) => (
                                    <input id={id} {...aria} className="input mono" value={form.organization} onChange={(e) => setForm((f) => ({ ...f, organization: e.target.value }))} placeholder="client-co" autoComplete="off" spellCheck={false} />
                                )}
                            </Field>
                            <Field label="Note" optional help="Shown to the organization with the offer." error={fieldError('note')}>
                                {(id, aria) => <input id={id} {...aria} className="input" value={form.note} maxLength={500} onChange={(e) => setForm((f) => ({ ...f, note: e.target.value }))} />}
                            </Field>
                        </div>
                        <div className="row wrapflex between">
                            <label className="row small" style={{ gap: 8 }}>
                                <input type="checkbox" checked={form.keepAccess} onChange={(e) => setForm((f) => ({ ...f, keepAccess: e.target.checked }))} />
                                {extension.organization?.name ?? 'This organization'} keeps access to install it
                            </label>
                            <button type="submit" className="btn" disabled={busy || !form.organization.trim()} aria-busy={busy || undefined}>
                                {busy && !found && <Icon name="spinner" spin />}
                                Transfer…
                            </button>
                        </div>
                    </form>
                )}
            </div>

            <Dialog
                open={Boolean(found)}
                title={`Offer ${extension.name} to ${found?.name ?? ''}?`}
                labelledBy="transfer-dialog-title"
                onClose={() => setFound(null)}
                footer={
                    <>
                        <button type="button" className="btn" onClick={() => setFound(null)}>
                            Cancel
                        </button>
                        <button type="button" className="btn btn-primary" onClick={offer} disabled={busy} data-confirm-transfer>
                            {busy && <Icon name="spinner" spin />}
                            Offer transfer
                        </button>
                    </>
                }
            >
                {found && (
                    <ul className="stack ink2" style={{ margin: 0, paddingLeft: 18 }}>
                        {offerConsequences(extension, found, { keepAccess: form.keepAccess }).map((line) => (
                            <li key={line}>{line}</li>
                        ))}
                    </ul>
                )}
            </Dialog>
        </section>
    );
}
