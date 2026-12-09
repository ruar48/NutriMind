<?php

namespace Database\Seeders\Support\Catalog;

use JsonException;

/**
 * The checkpoint questions of the Unity game's 18 missions, copied from the game's Assets/Resources/Content/*.json.
 *
 * game-questions.json keeps only what the web shows: each question's game ID, text, four options and the index of the
 * correct one, by game mission key and checkpoint ID. Seeded checkpoint answers use the game's own IDs and texts, so
 * they look exactly like answers synced from the game. Refresh the file when the game's questions change.
 */
final class GameQuestionCatalog
{
    /**
     * The loaded questions, by mission key and checkpoint ID.
     *
     * @var array<string, array<string, list<array{id: string, text: string, options: list<string>, correct: int}>>>|null
     */
    private static ?array $questions = null;

    /**
     * Get a mission's checkpoints with their questions, in game order (empty for a mission the game does not have).
     *
     * @return array<string, list<array{id: string, text: string, options: list<string>, correct: int}>>
     *
     * @throws JsonException
     */
    public static function checkpoints(string $gameKey): array
    {
        self::$questions ??= json_decode((string) file_get_contents(__DIR__.'/game-questions.json'), true, flags: JSON_THROW_ON_ERROR);

        return self::$questions[$gameKey] ?? [];
    }
}
