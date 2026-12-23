<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SchoolYear;
use App\Services\Setup\AcademicCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Makes a school year the active one (administrator only, see SchoolYearController).
 */
#[Middleware('role:admin')]
class SchoolYearActivationController extends Controller
{
    /**
     * Activate the school year: every other year and their terms are deactivated, and the term that covers
     * today becomes current when the year has no current term yet.
     */
    public function update(SchoolYear $schoolYear, AcademicCalendar $calendar): RedirectResponse
    {
        $currentTerm = $calendar->activateSchoolYear($schoolYear);

        $message = $currentTerm !== null
            ? "{$schoolYear->name} is now the active school year, and {$currentTerm->name} is the current term."
            : "{$schoolYear->name} is now the active school year. No term covers today, so choose the current term.";

        return redirect()->back(fallback: route('admin.school-years.show', $schoolYear))->with('status', $message);
    }
}
