<?php

use App\Models\AcademicTerm;
use App\Models\LearningModule;
use App\Models\LessonPlan;
use App\Models\Quiz;
use App\Models\SchoolYear;

it('preserves prior-year quarters and moves fourth-quarter content to Term 3', function () {
    $this->travelTo('2027-01-05 09:00:00');
    $previous = SchoolYear::factory()->create(['starts_on' => '2025-06-16', 'ends_on' => '2026-03-31']);
    $previousQuarter = AcademicTerm::factory()->for($previous)->create(['sequence' => 4, 'name' => '4th Quarter']);
    $current = SchoolYear::factory()->active()->create(['name' => '2026–2027', 'starts_on' => '2026-06-15', 'ends_on' => '2027-04-16']);
    $quarters = collect([
        ['1st Quarter', '2026-06-15', '2026-08-28'],
        ['2nd Quarter', '2026-08-31', '2026-11-27'],
        ['3rd Quarter', '2026-11-30', '2027-02-12'],
        ['4th Quarter', '2027-02-15', '2027-04-16'],
    ])->map(fn (array $dates, int $index): AcademicTerm => AcademicTerm::factory()->for($current)->create([
        'name' => $dates[0],
        'sequence' => $index + 1,
        'starts_on' => $dates[1],
        'ends_on' => $dates[2],
        'is_active' => $index === 2,
    ]));
    $quiz = Quiz::factory()->for($quarters[3], 'academicTerm')->create();
    $lessonPlan = LessonPlan::factory()->for($quarters[3], 'academicTerm')->create();
    $module = LearningModule::factory()->create(['quarter' => 4]);

    $migration = require database_path('migrations/2026_12_23_000000_adopt_three_term_calendar.php');
    $migration->up();

    expect($previousQuarter->refresh()->name)->toBe('4th Quarter');
    expect($current->terms()->pluck('name')->all())->toBe(['Term 1', 'Term 2', 'Term 3']);
    expect($current->refresh()->starts_on->toDateString())->toBe('2026-06-08');
    expect($current->ends_on->toDateString())->toBe('2027-04-08');
    expect($quarters[2]->refresh()->starts_on->toDateString())->toBe('2027-01-04');
    expect($quarters[2]->is_active)->toBeTrue();
    expect($quiz->refresh()->academic_term_id)->toBe($quarters[2]->id);
    expect($lessonPlan->refresh()->academic_term_id)->toBe($quarters[2]->id);
    expect($module->refresh()->quarter)->toBe(3);
});
