<?php

namespace Database\Seeders\Support\Catalog;

use App\Services\Setup\AcademicCalendar;

/**
 * The school profile, calendar and subjects of the demo school.
 */
final class SchoolCatalog
{
    /**
     * The DepEd School ID of the demo school (also the first six digits of the LRNs it issued).
     */
    public const SCHOOL_ID = '136742';

    /**
     * The name of the active school year.
     */
    public const ACTIVE_SCHOOL_YEAR = '2026–2027';

    /**
     * The name of the previous school year.
     */
    public const PREVIOUS_SCHOOL_YEAR = '2025–2026';

    /**
     * Get the school profile and the announcement shown on every portal.
     *
     * @return array<string, string>
     */
    public static function profile(): array
    {
        return [
            'school_name' => 'Mabini Elementary School',
            'school_id' => self::SCHOOL_ID,
            'school_address' => 'Apolinario Mabini Street, Barangay San Roque, Marikina City, Metro Manila 1801',
            'school_head' => 'Dr. Erlinda M. Castillo',
            'school_email' => 'mabini.es@nutrimind.test',
            'school_phone' => '(02) 8941-2357',
            'announcement' => 'Healthy Baon Week runs from November 9 to 20! Term 2 quizzes close on November 27, and our Parent-Teacher Conference is on Saturday, November 28.',
        ];
    }

    /**
     * Get the school years and their terms (first and last day of each term).
     *
     * @return list<array{name: string, starts_on: string, ends_on: string, is_active: bool, terms: list<array{0: string, 1: string}>}>
     */
    public static function schoolYears(): array
    {
        return [
            [
                'name' => self::PREVIOUS_SCHOOL_YEAR,
                'starts_on' => '2025-06-16',
                'ends_on' => '2026-03-31',
                'is_active' => false,
                'terms' => [
                    ['2025-06-16', '2025-08-22'],
                    ['2025-08-25', '2025-11-07'],
                    ['2025-11-10', '2026-01-30'],
                    ['2026-02-02', '2026-03-31'],
                ],
            ],
            [
                'name' => self::ACTIVE_SCHOOL_YEAR,
                'starts_on' => AcademicCalendar::DEPED_2026_TERMS[0][0],
                'ends_on' => AcademicCalendar::DEPED_2026_TERMS[2][1],
                'is_active' => true,
                'terms' => AcademicCalendar::DEPED_2026_TERMS,
            ],
        ];
    }

    /**
     * Get the subjects, keyed by subject code.
     *
     * @return array<string, array{name: string, short_name: string, description: string, color: string, icon: string}>
     */
    public static function subjects(): array
    {
        return [
            'HEALTH' => [
                'name' => 'Health',
                'short_name' => 'Health',
                'description' => 'MAPEH Health: nutrition, personal health, food safety and healthy habits for Grade 5 and Grade 6 learners.',
                'color' => 'berry',
                'icon' => 'heart-pulse',
            ],
            'SCIENCE' => [
                'name' => 'Science',
                'short_name' => 'Science',
                'description' => 'Living things and their environment: plants we eat, the digestive system, food chains and school gardening.',
                'color' => 'teal',
                'icon' => 'leaf',
            ],
            'PE' => [
                'name' => 'Physical Education',
                'short_name' => 'PE',
                'description' => 'MAPEH Physical Education: energy balance, active play, fitness and an active lifestyle.',
                'color' => 'indigo',
                'icon' => 'activity',
            ],
        ];
    }
}
