import { useState } from 'react';
import Dialog from '../Dialog';
import { Field } from '../Ui';
import { useAction } from '../review/Parts';

/**
 * Confirm a staff action. `reason` is `required`, `optional` or absent; `confirm` is a text the
 * staff member must type first (the id of what the action changes), for actions that are hard
 * to take back. `request({ reason, confirm })` sends it; the page reloads when it succeeds.
 */
export function ActionDialog({ open, onClose, title, children, submitLabel, busyLabel = 'Working…', danger = false, reason, reasonLabel = 'Reason', reasonHelp, confirm, confirmLabel, request, success, name = 'action' }) {
    const [text, setText] = useState('');
    const [typed, setTyped] = useState('');
    const [error, setError] = useState(null);
    const { run, busy } = useAction();
    const reasonReady = reason !== 'required' || text.trim().length >= 3;
    const confirmReady = !confirm || typed.trim() === confirm;
    const ready = reasonReady && confirmReady;

    function close() {
        setText('');
        setTyped('');
        setError(null);
        onClose();
    }

    function submit() {
        if (busy) {
            return;
        }
        if (!ready) {
            setError(reasonReady ? `Type ${confirm} to confirm.` : 'Give a reason: it is recorded with the action.');
            return;
        }
        setError(null);
        run(() => request({ reason: text.trim(), confirm: typed.trim() }), {
            success,
            onDone: close,
            onError: (e) => setError(e.field?.('reason') ?? e.field?.('confirm') ?? e.message),
        });
    }

    return (
        <Dialog
            open={open}
            onClose={close}
            title={title}
            labelledBy={`${name}-title`}
            footer={
                <>
                    <button type="button" className="btn" onClick={close}>
                        Cancel
                    </button>
                    <button type="button" className={danger ? 'btn btn-danger-solid' : 'btn btn-primary'} aria-disabled={!ready || busy} onClick={submit} data-confirm-action={name}>
                        {busy ? busyLabel : submitLabel}
                    </button>
                </>
            }
        >
            <div className="stack">
                {children}
                {reason && (
                    <Field label={reasonLabel} optional={reason === 'optional'} help={reasonHelp} error={confirm && reasonReady ? null : error}>
                        {(id, aria) => <textarea id={id} {...aria} className="textarea" data-autofocus data-action-reason value={text} onChange={(event) => setText(event.target.value)} />}
                    </Field>
                )}
                {confirm && (
                    <Field label={confirmLabel ?? `Type ${confirm} to confirm`} error={reasonReady ? error : null}>
                        {(id, aria) => <input id={id} {...aria} className="input mono" autoComplete="off" data-action-confirm value={typed} onChange={(event) => setTyped(event.target.value)} />}
                    </Field>
                )}
                {!reason && !confirm && error && (
                    <p role="alert" className="small" style={{ color: 'var(--fail)' }}>
                        {error}
                    </p>
                )}
            </div>
        </Dialog>
    );
}
