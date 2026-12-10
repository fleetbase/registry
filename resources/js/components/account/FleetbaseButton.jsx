import { usePage } from '@inertiajs/react';
import logoMark from '../../../images/fleetbase-icon.svg';

/** Fleetbase's mark. */
export function FleetbaseMark({ size = 18 }) {
    return <img src={logoMark} alt="" width={size} height={size} style={{ borderRadius: Math.round(size / 4) }} />;
}

/** Whether this registry has Sign in with Fleetbase set up (`auth.providers.fleetbase`). */
export function useFleetbaseSignIn() {
    return Boolean(usePage().props.auth?.providers?.fleetbase);
}
