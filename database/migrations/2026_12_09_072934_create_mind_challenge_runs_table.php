<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per "Test the Mind" challenge a learner played in the Unity game. The game names each run with its own
     * key, so uploading the same run again updates it instead of counting it twice. The points are not stored: they
     * are worked out from the counts when the learner's total is recalculated.
     */
    public function up(): void
    {
        Schema::create('mind_challenge_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->string('run_key', 40);
            $table->unsignedTinyInteger('correct_count')->default(0);
            $table->unsignedTinyInteger('wrong_count')->default(0);
            $table->timestamp('played_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'run_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mind_challenge_runs');
    }
};
