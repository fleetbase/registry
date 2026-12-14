import { FleetbaseMark, useFleetbaseSignIn } from './FleetbaseButton';
import { GithubMark, useGithubSignIn } from './GithubButton';

/**
 * "Continue with Fleetbase" and "Continue with GitHub" under an "or" rule, each shown only when
 * the registry has it set up. Plain links: the round trip to the provider is a full page
 * navigation, not an Inertia visit.
 */
export default function SignInProviders() {
    const fleetbase = useFleetbaseSignIn();
    const github = useGithubSignIn();

    if (!fleetbase && !github) {
        return null;
    }
    return (
        <>
            <div className="row small muted" style={{ gap: 12 }} aria-hidden="true">
                <span className="grow" style={{ borderTop: '1px solid var(--line)' }} />
                or
                <span className="grow" style={{ borderTop: '1px solid var(--line)' }} />
            </div>
            {fleetbase && (
                <a href="/auth/fleetbase" className="btn btn-lg" data-fleetbase-sign-in>
                    <FleetbaseMark />
                    Continue with Fleetbase
                </a>
            )}
            {github && (
                <a href="/auth/github" className="btn btn-lg" data-github-sign-in>
                    <GithubMark />
                    Continue with GitHub
                </a>
            )}
        </>
    );
}
