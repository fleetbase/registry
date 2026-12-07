<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ActsAsStaff;
use App\Http\Controllers\Admin\Concerns\ListsForStaff;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminAccountResource;
use App\Models\Account;
use App\Models\Event;
use App\Models\Token;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Fleetbase staff's view of the accounts in the registry. The list never matches on or shows a
 * full email address; `lookup` finds the account behind one exact address; opening an account
 * shows its address, organizations, tokens (masked) and history, and is itself recorded.
 * Staff suspend an account and lift a suspension. Needs the `admin` scope and a staff
 * organization; the writes need the website session.
 */
class AccountController extends Controller
{
    use ActsAsStaff;
    use ListsForStaff;

    /** The most organizations and tokens one account's page lists. */
    public const DETAIL_LIMIT = 100;

    public const EVENT_LIMIT = 30;

    /** One `admin.account_viewed` event per staff member and account in this many minutes. */
    public const VIEW_WINDOW_MINUTES = 15;

    public const STATUS_REMOVED = 'removed';

    public const STATUSES = [Account::STATUS_ACTIVE, Account::STATUS_PENDING_VERIFICATION, Account::STATUS_SUSPENDED, self::STATUS_REMOVED];

    /**
     * GET /v1/admin/accounts[?q=&status=&staff=&page=&per_page=] — newest first. `q` matches the
     * name, the username, the GitHub login or an `acct_` id, never the email address; `status`
     * is active, pending_verification, suspended or removed; `staff=1` keeps staff.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:191'],
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'staff' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $status = $request->input('status');

        $page = static::withStaffFlag(Account::withTrashed())
            ->withCount('memberships')
            ->when($request->filled('q'), fn (Builder $q) => $this->search($q, (string) $request->input('q'), ['name', 'username', 'github_login']))
            ->when($status === self::STATUS_REMOVED, fn (Builder $q) => $q->whereNotNull('deleted_at'))
            ->when($status !== null && $status !== self::STATUS_REMOVED, fn (Builder $q) => $q->where('status', $status)->whereNull('deleted_at'))
            ->when($request->boolean('staff'), fn (Builder $q) => $q->whereHas('organizations', fn (Builder $o) => $o->where('is_staff', true)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->paged($page, AdminAccountResource::collection($page->getCollection())->resolve($request));
    }

    /**
     * POST /v1/admin/accounts/lookup {email} — the id of the account with exactly this email
     * address. A POST so the address stays out of URLs, logs and browser history.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:191']]);

        // Addresses are stored in lower case.
        $account = Account::withTrashed()->where('email', Str::lower(trim($data['email'])))->first();

        if ($account === null) {
            return response()->error('No account has this email address.', 404);
        }

        return response()->json(['id' => $account->public_id]);
    }

    /**
     * GET /v1/admin/accounts/{id} — the account with its email address, organizations, tokens
     * (masked) and latest events. Records `admin.account_viewed` (once per staff member and
     * account in VIEW_WINDOW_MINUTES).
     */
    public function show(Request $request, string $account): JsonResponse
    {
        $found = static::find($account);

        if ($found === null) {
            return response()->error('Account not found.', 404);
        }

        $this->recordView($request, $found);

        $memberships = $found->memberships()
            ->with(['organization' => fn ($q) => $q->withTrashed()])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        $tokens = Token::query()
            ->where('account_uuid', $found->uuid)
            ->with(['organization' => fn ($q) => $q->withTrashed()])
            ->orderByRaw('revoked_at is not null')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        // What happened to the account and what it did.
        $events = Event::query()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('subject_type', $found->getMorphClass())->where('subject_uuid', $found->uuid))
                ->orWhere(fn (Builder $w) => $w->where('actor_type', $found->getMorphClass())->where('actor_uuid', $found->uuid)))
            ->with('actor')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::EVENT_LIMIT)
            ->get();

        return response()->json(AdminAccountResource::detailed($found, $memberships, $tokens, $events)->resolve($request));
    }

    /**
     * POST /v1/admin/accounts/{id}/suspend {reason, confirm} — the account can no longer sign in
     * and its tokens stop working; its website sessions are revoked. `confirm` is the account's
     * id. Its organizations, listings and instances are untouched. Staff accounts and the
     * caller's own are refused. Recorded as `account.suspended`.
     */
    public function suspend(Request $request, string $account): JsonResponse
    {
        $found = $this->existing($account);
        $data = $request->validate([
            'reason' => self::REASON,
            'confirm' => ['required', 'string', Rule::in([$found->public_id])],
        ], ['confirm.in' => 'Type the account id to confirm.']);
        $staff = $request->user();

        if ($staff instanceof Account && $staff->is($found)) {
            throw new ConflictHttpException('You cannot suspend your own account.');
        }

        if ($found->is_staff) {
            throw new ConflictHttpException('A staff account cannot be suspended here: remove it from the staff organization first.');
        }

        if ($found->status === Account::STATUS_SUSPENDED) {
            throw new ConflictHttpException('This account is already suspended.');
        }

        $sessions = 0;
        $this->act($request, 'account.suspended', $found, ['reason' => $data['reason']], function () use ($found, $staff, $data, &$sessions) {
            $found->forceFill([
                'status' => Account::STATUS_SUSPENDED,
                'meta' => array_merge((array) $found->meta, ['suspension' => [
                    'reason' => $data['reason'],
                    'by' => $staff instanceof Account ? $staff->public_id : null,
                    'at' => now()->toIso8601String(),
                    'previous_status' => $found->status,
                ]]),
            ])->save();

            // Signed out everywhere. Personal tokens are refused while the account is suspended
            // and work again when the suspension is lifted.
            $sessions = Token::query()
                ->where('account_uuid', $found->uuid)
                ->where('prefix', Token::PREFIX_SESSION)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);

            return ['sessions_revoked' => $sessions];
        });

        return response()->json(['id' => $found->public_id, 'status' => $found->status, 'sessions_revoked' => $sessions]);
    }

    /**
     * POST /v1/admin/accounts/{id}/unsuspend {reason} — lift the suspension: the account goes
     * back to the status it had. Recorded as `account.unsuspended`.
     */
    public function unsuspend(Request $request, string $account): JsonResponse
    {
        $found = $this->existing($account);
        $data = $request->validate(['reason' => self::REASON]);

        if ($found->status !== Account::STATUS_SUSPENDED) {
            throw new ConflictHttpException('This account is not suspended.');
        }

        $previous = $found->meta['suspension']['previous_status'] ?? null;
        $status = in_array($previous, [Account::STATUS_ACTIVE, Account::STATUS_PENDING_VERIFICATION], true)
            ? $previous
            : ($found->hasVerifiedEmail() ? Account::STATUS_ACTIVE : Account::STATUS_PENDING_VERIFICATION);

        $this->act($request, 'account.unsuspended', $found, ['reason' => $data['reason'], 'status' => $status], function () use ($found, $status) {
            $meta = (array) $found->meta;
            unset($meta['suspension']);
            $found->forceFill(['status' => $status, 'meta' => $meta])->save();
        });

        return response()->json(['id' => $found->public_id, 'status' => $found->status, 'sessions_revoked' => 0]);
    }

    /**
     * The account an action changes: not a removed one.
     */
    protected function existing(string $id): Account
    {
        $found = static::find($id) ?? throw new NotFoundHttpException('Account not found.');

        if ($found->trashed()) {
            throw new ConflictHttpException('This account was removed.');
        }

        return $found;
    }

    /**
     * An account by `acct_` id, removed ones included, with whether it is staff.
     */
    public static function find(string $id): ?Account
    {
        return static::withStaffFlag(Account::withTrashed())->withCount('memberships')->where('public_id', $id)->first();
    }

    /**
     * Adds `is_staff`: whether the account belongs to a staff organization.
     */
    public static function withStaffFlag(Builder $query): Builder
    {
        return $query->withExists(['organizations as is_staff' => fn (Builder $q) => $q->where('is_staff', true)]);
    }

    protected function recordView(Request $request, Account $account): void
    {
        $staff = $request->user();

        if (! $staff instanceof Account) {
            return;
        }

        $recent = Event::query()
            ->where('kind', 'admin.account_viewed')
            ->where('subject_type', $account->getMorphClass())
            ->where('subject_uuid', $account->uuid)
            ->where('actor_type', $staff->getMorphClass())
            ->where('actor_uuid', $staff->uuid)
            ->where('created_at', '>', now()->subMinutes(self::VIEW_WINDOW_MINUTES))
            ->exists();

        if (! $recent) {
            Event::record('admin.account_viewed', $account, $staff, [], $request->ip());
        }
    }
}
