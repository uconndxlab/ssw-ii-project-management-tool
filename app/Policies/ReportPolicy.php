<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Report builder access is its own layer. System admins only, until covering
 * admins are defined. The reportable stays on the signature for that expansion.
 */
class ReportPolicy
{
    public function viewAny(User $user, Model $reportable): bool
    {
        return $this->canManageReports($user, $reportable);
    }

    public function view(User $user, Report $report): bool
    {
        return $this->canManageReports($user, $report->reportable);
    }

    public function create(User $user, Model $reportable): bool
    {
        return $this->canManageReports($user, $reportable);
    }

    public function update(User $user, Report $report): bool
    {
        return $this->canManageReports($user, $report->reportable);
    }

    public function delete(User $user, Report $report): bool
    {
        return $this->canManageReports($user, $report->reportable);
    }

    public function export(User $user, Report $report): bool
    {
        return $this->canManageReports($user, $report->reportable);
    }

    public function duplicate(User $user, Report $report): bool
    {
        return $this->canManageReports($user, $report->reportable);
    }

    private function canManageReports(User $user, ?Model $reportable): bool
    {
        return $user->isSystemAdmin();
    }
}
