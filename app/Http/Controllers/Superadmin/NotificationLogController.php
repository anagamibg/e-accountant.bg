<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\NotificationLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Delivery log for the mails the portal sends.
 */
class NotificationLogController extends Controller
{
    public function index(Request $request): Response
    {
        $logs = NotificationLog::query()
            ->with(['user:id,name', 'company:id,name'])
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('type'), fn ($query, $type) => $query->where('type', $type))
            ->latest('id')
            ->paginate(40)
            ->withQueryString();

        $logs->through(fn (NotificationLog $log): array => [
            'id' => $log->id,
            'type' => $log->type,
            'recipient' => $log->recipient,
            'status' => $log->status,
            'error' => $log->error,
            'user' => $log->user?->name,
            'company' => $log->company?->name,
            'sent_at' => $log->sent_at?->toIso8601String(),
            'created_at' => $log->created_at?->toIso8601String(),
        ]);

        return Inertia::render('superadmin/notifications', [
            'logs' => $logs,
            'types' => NotificationLog::query()->distinct()->orderBy('type')->pluck('type')->all(),
            'filters' => [
                'status' => $request->query('status'),
                'type' => $request->query('type'),
            ],
        ]);
    }
}
