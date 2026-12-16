<?php

namespace App\Observers;

use App\Models\ConsultationRequest;
use App\Models\RedFlagCheck;
use App\Support\Staff\StaffAlerts;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * PRD 11 E8: one place that sees every red-flag stop (screening, emergency escalation) and every new consultation or
 * referral request, so no screen can forget the staff email. Runs after the transaction commits.
 */
class StaffAlertObserver implements ShouldHandleEventsAfterCommit
{
    /** A new stopped check, or a new open request. */
    public function created(RedFlagCheck|ConsultationRequest $model): void
    {
        $needsReview = $model instanceof RedFlagCheck ? $model->isLocked() : $model->isOpen();

        if ($needsReview) {
            StaffAlerts::patientNeedsReview($model->patient_id);
        }
    }

    /** An existing check that got a new stop time (a new screening stop or an escalation); not a re-save or an unlock. */
    public function updated(RedFlagCheck|ConsultationRequest $model): void
    {
        if ($model instanceof RedFlagCheck && $model->isLocked() && $model->wasChanged('stopped_at')) {
            StaffAlerts::patientNeedsReview($model->patient_id);
        }
    }
}
