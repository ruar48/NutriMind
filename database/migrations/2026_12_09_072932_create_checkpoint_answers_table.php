<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per question a learner answered in a mission checkpoint of the Unity game, as uploaded by the game's
     * progress sync. The questions live in the game, so the row keeps the game's question key and the texts the
     * learner saw; the texts are null for saves made before the game sent them.
     */
    public function up(): void
    {
        Schema::create('checkpoint_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mission_progress_id')->constrained('mission_progress')->cascadeOnDelete();
            $table->string('checkpoint_key', 60);
            $table->string('question_key', 80);
            $table->unsignedTinyInteger('position');
            $table->text('question_text')->nullable();
            $table->string('selected_answer', 500)->nullable();
            $table->string('correct_answer', 500)->nullable();
            $table->boolean('is_correct');
            $table->timestamps();

            $table->unique(['mission_progress_id', 'question_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('checkpoint_answers');
    }
};
