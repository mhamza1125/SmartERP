<?php

namespace App\Http\Controllers;

use App\Http\Requests\ActivityLogFilterRequest;
use App\Models\ActivityLog;
use App\Repositories\ActivityLogRepository;
use App\Support\ActivitySubjects;

/**
 * Settings > Activity Log: who created, changed or deleted what, and when. Read only.
 */
class ActivityLogController extends Controller
{
    public function __construct(private ActivityLogRepository $activityLogRepository)
    {
        $this->middleware(['auth', 'all']);
    }

    public function index(ActivityLogFilterRequest $request)
    {
        $this->authorize('access', ActivityLog::class);
        $filters = $request->validated();
        $record = $this->activityLogRepository->parseRecord($filters['record'] ?? null);

        return view('activityLog', [
            'filters' => $filters,
            'entries' => $this->activityLogRepository->search($filters),
            'options' => $this->activityLogRepository->filterOptions(),
            'recordLabel' => $record ? ActivitySubjects::label($record[0]).' #'.$record[1] : null,
        ]);
    }

    public function show(int $id)
    {
        $this->authorize('show', ActivityLog::class);

        return view('activityLogInfo', [
            'entry' => $this->activityLogRepository->entry($id),
        ]);
    }
}
