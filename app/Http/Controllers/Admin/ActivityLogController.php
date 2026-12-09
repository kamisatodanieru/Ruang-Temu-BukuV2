<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\AuditArchiveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public function __construct(
        private readonly AuditArchiveService $auditArchiveService,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ActivityLog::class);

        $search = $this->queryScalar($request, 'search', 150);
        $actionFilter = $this->queryScalar($request, 'action', 80);

        $logs = ActivityLog::query()
            ->select([
                'id',
                'user_id',
                'action',
                'subject_type',
                'subject_id',
                'description',
                'ip_address',
                'created_at',
            ])
            ->with('user:id,name,email')
            ->when($search !== '', function ($query) use ($search) {
                $escaped = addcslashes($search, '%_\\');
                $query->where(function ($subQuery) use ($escaped) {
                    $subQuery->where('description', 'like', "%{$escaped}%")
                        ->orWhere('action', 'like', "%{$escaped}%")
                        ->orWhereHas('user', function ($userQuery) use ($escaped) {
                            $userQuery->where('name', 'like', "%{$escaped}%")
                                ->orWhere('email', 'like', "%{$escaped}%");
                        });
                });
            })
            ->when($actionFilter !== '', function ($query) use ($actionFilter) {
                $query->where('action', $actionFilter);
            })
            ->latest('id')
            ->paginate(20)
            ->appends(array_filter([
                'search' => $search,
                'action' => $actionFilter,
            ], static fn (string $v): bool => $v !== ''));

        $availableActions = ActivityLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        return view('admin.audit-logs.index', [
            'logs' => $logs,
            'availableActions' => $availableActions,
            'retentionPolicy' => $this->auditArchiveService->getRetentionPolicy(),
            'filters' => [
                'search' => $search,
                'action' => $actionFilter,
            ],
        ]);
    }
}
