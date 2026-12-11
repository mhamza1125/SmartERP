<?php

namespace App\Http\View\Composers;

use App\Models\ActivityLog;
use App\Repositories\ActivityLogRepository;
use App\Support\ActivitySubjects;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * History block under record pages (partial activityHistory, included by the main layout).
 * The page is found by its route name (ActivitySubjects::pages()); other pages get nothing.
 * Everyone who may open the page sees who created / last changed the record; users with
 * Activity Log access also see the list of changes. A failure here never breaks the page.
 */
class ActivityHistoryComposer
{
    public function __construct(private ActivityLogRepository $activityLogRepository)
    {
    }

    public function compose(View $view): void
    {
        $view->with('activityHistory', $this->history());
    }

    private function history(): ?array
    {
        $user = auth()->user();
        $route = request()->route();
        $name = $route?->getName();
        $pages = $name ? ActivitySubjects::pages() : [];
        if (! $user || ! isset($pages[$name]) || request()->method() !== 'GET') {
            return null;
        }

        try {
            $param = collect($route->parameters())->first();
            if ($param instanceof Model) {
                $param = $param->getKey();
            }
            if ($param === null || $param === '') {
                return null;
            }

            $subjects = [];
            foreach ($pages[$name] as [$class, $resolver]) {
                $id = $resolver === 'id' ? $param : $resolver($param);
                if ($id !== null && $id !== '' && ctype_digit((string) $id)) {
                    $subjects[] = [$class, (int) $id];
                }
            }

            $canSee = $user->can('access', ActivityLog::class);
            $history = $this->activityLogRepository->history($subjects, $canSee);
            if ($history) {
                $history['can_see'] = $canSee;
                $history['can_open'] = $user->can('show', ActivityLog::class);
            }

            return $history;
        } catch (\Throwable $e) {
            Log::error('Activity history failed on '.$name.': '.$e->getMessage());

            return null;
        }
    }
}
