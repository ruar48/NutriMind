<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('school_years')->whereDate('starts_on', '>=', '2026-06-01')->orderBy('id')
                ->each(fn (object $year) => $this->convertTerms($year));

            DB::table('learning_modules')->where('quarter', '>', 3)->update(['quarter' => 3]);
        });
    }

    private function convertTerms(object $year): void
    {
        $terms = DB::table('academic_terms')->where('school_year_id', $year->id)->orderBy('sequence')->orderBy('id')->get();
        if ($terms->isEmpty()) {
            return;
        }

        $officialDates = [
            1 => ['2026-06-08', '2026-09-15'],
            2 => ['2026-09-16', '2026-12-18'],
            3 => ['2027-01-04', '2027-04-08'],
        ];
        $yearDates = [substr($year->starts_on, 0, 10), substr($year->ends_on, 0, 10)];
        $groups = $terms->groupBy(fn (object $term): int => min((int) $term->sequence, 3));
        $usesOfficialDates = $groups->count() === 3 && $terms->contains(fn (object $term): bool => $term->sequence > 3)
            && ($yearDates === ['2026-06-08', '2027-04-08'] || $this->isOriginalDemoCalendar($year, $yearDates));

        if ($usesOfficialDates && $yearDates !== ['2026-06-08', '2027-04-08']) {
            DB::table('school_years')->where('id', $year->id)->update(['starts_on' => '2026-06-08', 'ends_on' => '2027-04-08']);
        }

        $activeSequence = null;
        if ($usesOfficialDates && $year->is_active && $terms->contains('is_active', true)) {
            foreach ($officialDates as $sequence => [$startsOn]) {
                if ($startsOn <= today()->toDateString()) {
                    $activeSequence = $sequence;
                }
            }
        }

        // Release the names before assigning the canonical labels within the unique school-year/name index.
        foreach ($terms as $term) {
            DB::table('academic_terms')->where('id', $term->id)->update(['name' => (string) Str::uuid()]);
        }

        foreach ($groups as $sequence => $group) {
            $primary = $group->first();
            $mergedIds = $group->skip(1)->pluck('id');
            if ($mergedIds->isNotEmpty()) {
                foreach (['quizzes', 'lesson_plans'] as $table) {
                    DB::table($table)->whereIn('academic_term_id', $mergedIds)->update(['academic_term_id' => $primary->id]);
                }
                DB::table('academic_terms')->whereIn('id', $mergedIds)->delete();
            }

            [$startsOn, $endsOn] = $usesOfficialDates
                ? $officialDates[$sequence]
                : [$group->min('starts_on'), $group->max('ends_on')];

            DB::table('academic_terms')->where('id', $primary->id)->update([
                'name' => 'Term '.$sequence,
                'sequence' => $sequence,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'is_active' => $usesOfficialDates ? $activeSequence === $sequence : $group->contains('is_active', true),
            ]);
        }
    }

    private function isOriginalDemoCalendar(object $year, array $dates): bool
    {
        return $dates === ['2026-06-15', '2027-04-16'] && $year->name === '2026–2027'
            && DB::table('school_years')->where('id', '!=', $year->id)
                ->whereDate('starts_on', '<=', '2027-04-08')->whereDate('ends_on', '>=', '2026-06-08')->doesntExist();
    }

    public function down(): void
    {
        throw new RuntimeException('The original quarter assignments cannot be reconstructed after merging them into Term 3.');
    }
};
