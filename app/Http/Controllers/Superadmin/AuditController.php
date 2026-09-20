<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

/**
 * Who did what, and when.
 */
class AuditController extends Controller
{
    public function index(Request $request): Response
    {
        $activities = Activity::query()
            ->with(['causer' => fn (MorphTo $query) => $query->withTrashed()])
            ->when($request->query('event'), fn ($query, $event) => $query->where('event', $event))
            ->when($request->string('search')->trim()->value(), function ($query, string $search): void {
                $term = '%'.trim($search).'%';
                $query->where(function ($inner) use ($term): void {
                    $inner->where('description', 'like', $term)
                        ->orWhere('event', 'like', $term);
                });
            })
            ->latest('id')
            ->paginate(40)
            ->withQueryString();

        $activities->through(fn (Activity $activity): array => [
            'id' => $activity->id,
            'event' => $activity->event,
            'description' => $activity->description,
            'causer' => $activity->causer?->getAttribute('name'),
            'subject_type' => class_basename((string) $activity->subject_type),
            'subject_id' => $activity->subject_id,
            'properties' => $activity->properties,
            'created_at' => $activity->created_at?->toIso8601String(),
        ]);

        return Inertia::render('superadmin/audit', [
            'activities' => $activities,
            'events' => Activity::query()
                ->whereNotNull('event')
                ->distinct()
                ->orderBy('event')
                ->pluck('event')
                ->all(),
            'filters' => [
                'event' => $request->query('event'),
                'search' => $request->query('search'),
            ],
        ]);
    }
}
