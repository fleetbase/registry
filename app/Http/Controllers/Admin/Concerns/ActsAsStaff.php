<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A staff action from the admin console: the change and its audit event are written together,
 * or not at all. If the event cannot be recorded the action fails.
 */
trait ActsAsStaff
{
    /** What `reason` must be on an action that needs one. */
    public const REASON = ['required', 'string', 'min:3', 'max:500'];

    /**
     * Run `$change` and record `$kind` about `$subject` with the caller as actor, in one
     * transaction. `$change` may return more payload for the event.
     *
     * @param  callable(): (array<string, mixed>|null)  $change
     * @param  array<string, mixed>  $payload
     */
    protected function act(Request $request, string $kind, Model $subject, array $payload, callable $change): Event
    {
        return DB::transaction(function () use ($request, $kind, $subject, $payload, $change) {
            $more = $change();

            return Event::recordOrFail($kind, $subject, $request->user(), $payload + (is_array($more) ? $more : []), $request->ip());
        });
    }
}
