<?php

namespace App\Http\Requests\Admin;

use App\Models\AcademicTerm;
use App\Models\SchoolYear;

class UpdateAcademicTermRequest extends AcademicTermFormRequest
{
    /**
     * Get the school year of the term being edited.
     */
    protected function schoolYear(): SchoolYear
    {
        return $this->term()->schoolYear;
    }

    /**
     * Get the term being edited (the route's term).
     */
    protected function term(): AcademicTerm
    {
        return $this->route('term');
    }
}
