<?php

namespace App\Services\Setup;

use App\Models\AcademicTerm;
use App\Models\SchoolYear;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * School-year and term bookkeeping for the administrator's academic setup.
 *
 * Exactly one school year is active at a time, and only one term of the active year is current.
 * Date comparisons happen in PHP because seeded and Eloquent-written date columns use different
 * string formats ("2026-06-15" and "2026-06-15 00:00:00"), which string comparisons in SQL would mix up.
 */
class AcademicCalendar
{
    /**
     * The number of terms in the current DepEd calendar.
     */
    public const TERMS_PER_YEAR = 3;

    public const THREE_TERM_CUTOVER = '2026-06-01';

    public const DEPED_2026_TERMS = [
        ['2026-06-08', '2026-09-15'],
        ['2026-09-16', '2026-12-18'],
        ['2027-01-04', '2027-04-08'],
    ];

    public static function termCount(DateTimeInterface $startsOn): int
    {
        return $startsOn->format('Y-m-d') < self::THREE_TERM_CUTOVER ? 4 : self::TERMS_PER_YEAR;
    }

    /**
     * Use the official 2026–2027 schedule, or split other years into consecutive periods.
     *
     * The days that do not divide evenly go to the first terms, one each.
     *
     * @return list<array{name: string, sequence: int, starts_on: string, ends_on: string}>
     */
    public function termPlan(DateTimeInterface $startsOn, DateTimeInterface $endsOn): array
    {
        $start = CarbonImmutable::parse($startsOn->format('Y-m-d'));
        $end = CarbonImmutable::parse($endsOn->format('Y-m-d'));
        if ($start->toDateString() === self::DEPED_2026_TERMS[0][0] && $end->toDateString() === self::DEPED_2026_TERMS[2][1]) {
            return array_map(fn (array $dates, int $index): array => [
                'name' => self::termName($index + 1, $start),
                'sequence' => $index + 1,
                'starts_on' => $dates[0],
                'ends_on' => $dates[1],
            ], self::DEPED_2026_TERMS, array_keys(self::DEPED_2026_TERMS));
        }

        $termCount = self::termCount($start);
        $days = (int) $start->diffInDays($end) + 1;
        $baseLength = intdiv($days, $termCount);
        $extraDays = $days % $termCount;

        $plan = [];
        $cursor = $start;

        for ($index = 0; $index < $termCount; $index++) {
            $length = $baseLength + ($index < $extraDays ? 1 : 0);
            $termEnd = $cursor->addDays($length - 1);

            $plan[] = [
                'name' => self::termName($index + 1, $start),
                'sequence' => $index + 1,
                'starts_on' => $cursor->toDateString(),
                'ends_on' => $termEnd->toDateString(),
            ];

            $cursor = $termEnd->addDay();
        }

        return $plan;
    }

    /**
     * Create the academic terms of a school year from its date range.
     *
     * @return Collection<int, AcademicTerm>
     */
    public function createTerms(SchoolYear $schoolYear): Collection
    {
        return collect($this->termPlan($schoolYear->starts_on, $schoolYear->ends_on))
            ->map(fn (array $term): AcademicTerm => $schoolYear->terms()->create($term));
    }

    /**
     * Make the school year the only active one and pick its current term.
     *
     * Every other school year and every term of another year is deactivated. When none of the year's
     * terms is active yet, the term whose dates include today becomes the current one (if any).
     * Returns the year's current term afterwards, or null when it has none.
     */
    public function activateSchoolYear(SchoolYear $schoolYear): ?AcademicTerm
    {
        return DB::transaction(function () use ($schoolYear): ?AcademicTerm {
            SchoolYear::query()->whereKeyNot($schoolYear->getKey())->where('is_active', true)->update(['is_active' => false]);
            $schoolYear->forceFill(['is_active' => true])->save();

            AcademicTerm::query()
                ->where('school_year_id', '!=', $schoolYear->getKey())
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $terms = $schoolYear->terms()->get();
            $currentTerm = $terms->firstWhere('is_active', true);

            if ($currentTerm instanceof AcademicTerm) {
                return $currentTerm;
            }

            $todaysTerm = $terms->first(fn (AcademicTerm $term): bool => $this->includesToday($term->starts_on, $term->ends_on));
            $todaysTerm?->forceFill(['is_active' => true])->save();

            return $todaysTerm;
        });
    }

    /**
     * Make the term the only current term.
     */
    public function activateTerm(AcademicTerm $term): void
    {
        DB::transaction(function () use ($term): void {
            AcademicTerm::query()->whereKeyNot($term->getKey())->where('is_active', true)->update(['is_active' => false]);
            $term->forceFill(['is_active' => true])->save();
        });
    }

    /**
     * Get the first school year (by start date) whose dates overlap the range, ignoring one school year.
     */
    public function overlappingSchoolYear(DateTimeInterface $startsOn, DateTimeInterface $endsOn, ?int $ignoreId = null): ?SchoolYear
    {
        return SchoolYear::query()
            ->when($ignoreId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignoreId))
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->first(fn (SchoolYear $schoolYear): bool => $this->overlaps($schoolYear->starts_on, $schoolYear->ends_on, $startsOn, $endsOn));
    }

    /**
     * Get the first term of the school year (in sequence order) whose dates overlap the range, ignoring one term.
     */
    public function overlappingTerm(SchoolYear $schoolYear, DateTimeInterface $startsOn, DateTimeInterface $endsOn, ?int $ignoreId = null): ?AcademicTerm
    {
        return $schoolYear->terms()
            ->when($ignoreId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignoreId))
            ->get()
            ->first(fn (AcademicTerm $term): bool => $this->overlaps($term->starts_on, $term->ends_on, $startsOn, $endsOn));
    }

    /**
     * Determine whether two inclusive date ranges share at least one day.
     */
    public function overlaps(DateTimeInterface $firstStart, DateTimeInterface $firstEnd, DateTimeInterface $secondStart, DateTimeInterface $secondEnd): bool
    {
        return $firstStart->format('Y-m-d') <= $secondEnd->format('Y-m-d')
            && $secondStart->format('Y-m-d') <= $firstEnd->format('Y-m-d');
    }

    /**
     * Determine whether an inclusive date range includes today (in the application timezone).
     */
    public function includesToday(DateTimeInterface $startsOn, DateTimeInterface $endsOn): bool
    {
        $today = today()->toDateString();

        return $startsOn->format('Y-m-d') <= $today && $today <= $endsOn->format('Y-m-d');
    }

    /**
     * Get the period name used by the calendar for that school year.
     */
    public static function termName(int $sequence, DateTimeInterface $startsOn): string
    {
        if (self::termCount($startsOn) === self::TERMS_PER_YEAR) {
            return 'Term '.$sequence;
        }

        $suffix = match (true) {
            in_array($sequence % 100, [11, 12, 13], true) => 'th',
            $sequence % 10 === 1 => 'st',
            $sequence % 10 === 2 => 'nd',
            $sequence % 10 === 3 => 'rd',
            default => 'th',
        };

        return $sequence.$suffix.' Quarter';
    }
}
