<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ListsForStaff;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminRefs;
use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\Organization;
use App\Models\Purchase;
use App\Models\Release;
use App\Models\Token;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Fleetbase staff's view of the audit log: what happened across the registry, to what, by whom
 * and when. Of an event's payload only the keys in DETAIL_KEYS are shown, and never an IP
 * address. Needs the `admin` scope and a staff organization.
 */
class EventController extends Controller
{
    use ListsForStaff;

    public const PER_PAGE = 50;

    /** What a public id's prefix names: the subjects an event can be filtered by. */
    public const SUBJECTS = [
        'acct' => Account::class,
        'org' => Organization::class,
        'inst' => Instance::class,
        'ext' => Extension::class,
        'rel' => Release::class,
        'lic' => Licence::class,
        'tok' => Token::class,
        'pur' => Purchase::class,
    ];

    /**
     * The payload keys shown. Everything else stays in the log: email addresses, codes, token
     * and Stripe ids are never among them.
     */
    public const DETAIL_KEYS = ['reason', 'via', 'scopes', 'fields', 'role', 'version', 'status', 'from', 'to', 'was', 'kind', 'source'];

    public const DETAIL_LENGTH = 300;

    /**
     * GET /v1/admin/events[?kind=&subject=&actor=&from=&to=&page=&per_page=] — newest first.
     * `kind` is a whole kind (`account.login`) or its first part (`account`); `subject` is the
     * public id of an account, organization, instance, extension, release, licence, token or
     * purchase; `actor` is an `acct_` id; `from` and `to` are dates (inclusive).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['nullable', 'string', 'max:100', 'regex:/^[a-z_]+(\.[a-z_]+)*$/'],
            'subject' => ['nullable', 'string', 'max:191'],
            'actor' => ['nullable', 'string', 'max:191'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $kind = $request->input('kind');

        $page = Event::query()
            ->with('actor')
            ->when($kind !== null && str_contains($kind, '.'), fn (Builder $q) => $q->where('kind', $kind))
            ->when($kind !== null && ! str_contains($kind, '.'), fn (Builder $q) => $q->where('kind', 'like', $kind.'.%'))
            ->when($request->filled('subject'), fn (Builder $q) => $this->whereMorph($q, 'subject', static::resolve((string) $request->input('subject'))))
            ->when($request->filled('actor'), fn (Builder $q) => $this->whereMorph($q, 'actor', Account::withTrashed()->where('public_id', $request->input('actor'))->first()))
            ->when($request->filled('from'), fn (Builder $q) => $q->where('created_at', '>=', Carbon::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn (Builder $q) => $q->where('created_at', '<=', Carbon::parse($request->input('to'))->endOfDay()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request, self::PER_PAGE));

        $subjects = $this->subjects($page->getCollection());

        return $this->paged($page, $page->getCollection()->map(fn (Event $event) => AdminRefs::event($event) + [
            'subject' => static::subject($event, $subjects),
            'detail' => static::detail($event),
        ])->all());
    }

    /**
     * The model a public id names (removed ones included), or null.
     */
    public static function resolve(string $id): ?Model
    {
        $class = self::SUBJECTS[Str::before($id, '_')] ?? null;

        if ($class === null) {
            return null;
        }

        $query = $class::query();

        return (in_array(SoftDeletes::class, class_uses_recursive($class), true) ? $query->withTrashed() : $query)->where('public_id', $id)->first();
    }

    /**
     * Events whose subject (or actor) is `$model`; none when there is no such model.
     */
    protected function whereMorph(Builder $query, string $relation, ?Model $model): Builder
    {
        return $model === null
            ? $query->whereRaw('1 = 0')
            : $query->where($relation.'_type', $model->getMorphClass())->where($relation.'_uuid', $model->getKey());
    }

    /**
     * The subjects of a page of events, by type and uuid: one query per type.
     *
     * @param  Collection<int, Event>  $events
     * @return array<string, Collection<string, Model>>
     */
    protected function subjects(Collection $events): array
    {
        $known = array_flip(array_map(fn (string $class) => (new $class)->getMorphClass(), self::SUBJECTS));

        return $events
            ->filter(fn (Event $event) => isset($known[$event->subject_type]) && $event->subject_uuid !== null)
            ->groupBy('subject_type')
            ->map(function (Collection $group, string $type) use ($known) {
                $class = self::SUBJECTS[$known[$type]];
                $query = $class::query();
                $query = in_array(SoftDeletes::class, class_uses_recursive($class), true) ? $query->withTrashed() : $query;

                return $query->whereIn('uuid', $group->pluck('subject_uuid')->unique()->all())->get()->keyBy('uuid');
            })
            ->all();
    }

    /**
     * `{type, id, label, slug}` for the event's subject: `type` is the first part of a public
     * id (`acct`, `org`, `inst`…), or null when the subject is something the console has no
     * page for.
     *
     * @param  array<string, Collection<string, Model>>  $subjects
     */
    protected static function subject(Event $event, array $subjects): ?array
    {
        $model = ($subjects[$event->subject_type] ?? collect())->get($event->subject_uuid);

        if ($model === null) {
            return null;
        }

        return [
            'type' => Str::before((string) $model->public_id, '_'),
            'id' => $model->public_id,
            'label' => match (true) {
                $model instanceof Account => $model->name ?? $model->username,
                $model instanceof Release => $model->version,
                $model instanceof Licence, $model instanceof Purchase => null,
                default => $model->name,
            },
            'slug' => $model instanceof Organization || $model instanceof Extension ? $model->slug : null,
        ];
    }

    /**
     * The payload's shown keys: scalars and lists of scalars only, long text cut.
     *
     * @return array<string, scalar|list<scalar>>
     */
    protected static function detail(Event $event): array
    {
        $detail = [];
        $scalar = fn ($value) => is_string($value) ? Str::limit($value, self::DETAIL_LENGTH) : $value;

        foreach (self::DETAIL_KEYS as $key) {
            $value = $event->payload[$key] ?? null;

            if (is_scalar($value) && $value !== '') {
                $detail[$key] = $scalar($value);
            } elseif (is_array($value) && array_is_list($value) && $value !== [] && collect($value)->every(fn ($item) => is_scalar($item))) {
                $detail[$key] = array_map($scalar, $value);
            }
        }

        return $detail;
    }
}
