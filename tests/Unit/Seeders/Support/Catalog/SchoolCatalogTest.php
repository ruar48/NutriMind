<?php

use Database\Seeders\Support\Catalog\SchoolCatalog;

it('uses the official three-term calendar for school year 2026–2027', function () {
    $active = collect(SchoolCatalog::schoolYears())->firstWhere('is_active', true);

    expect($active['name'])->toBe('2026–2027');
    expect($active['starts_on'])->toBe('2026-06-08');
    expect($active['ends_on'])->toBe('2027-04-08');
    expect($active['terms'])->toBe([
        ['2026-06-08', '2026-09-15'],
        ['2026-09-16', '2026-12-18'],
        ['2027-01-04', '2027-04-08'],
    ]);
});

it('keeps each term inside its school year without overlapping other terms', function (array $schoolYear) {
    expect($schoolYear['terms'])->toHaveCount($schoolYear['is_active'] ? 3 : 4);
    expect($schoolYear['terms'][0][0])->toBe($schoolYear['starts_on']);
    expect(end($schoolYear['terms'])[1])->toBe($schoolYear['ends_on']);

    foreach ($schoolYear['terms'] as $index => [$startsOn, $endsOn]) {
        expect($startsOn)->toBeLessThan($endsOn);

        if ($index > 0) {
            expect($startsOn)->toBeGreaterThan($schoolYear['terms'][$index - 1][1]);
        }
    }
})->with(fn (): array => array_map(fn (array $schoolYear): array => [$schoolYear], array_column(SchoolCatalog::schoolYears(), null, 'name')));

it('keeps only one school year active', function () {
    expect(collect(SchoolCatalog::schoolYears())->where('is_active', true))->toHaveCount(1);
});

it('describes a plausible Philippine public school', function () {
    $profile = SchoolCatalog::profile();

    expect($profile['school_name'])->toBe('Mabini Elementary School');
    expect($profile['school_id'])->toMatch('/^\d{6}$/');
    expect($profile['school_address'])->toContain('Metro Manila');
    expect(mb_strlen($profile['announcement']))->toBeLessThanOrEqual(500);
});

it('colors and labels the three subjects', function () {
    $subjects = SchoolCatalog::subjects();
    $palette = ['leaf', 'carrot', 'sun', 'berry', 'grape', 'sky', 'teal', 'lime', 'pink', 'indigo', 'slate'];
    $icons = require dirname(__DIR__, 4).'/Fixtures/icon-names.php';

    expect(array_keys($subjects))->toBe(['HEALTH', 'SCIENCE', 'PE']);

    foreach ($subjects as $code => $subject) {
        expect($code)->toMatch('/^[A-Z0-9-]{1,20}$/');
        expect($palette)->toContain($subject['color']);
        expect($icons)->toContain($subject['icon']);
    }
});
