<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rag_queries', function (Blueprint $table) {
            $table->id();
            $table->string('collection');
            $table->text('question');
            $table->text('answer');
            $table->boolean('found');
            $table->string('mode', 20);
            $table->json('options')->nullable();
            // What the model was given, without the passage text: file, section, scope, similarity, chunk_index.
            $table->json('sources')->nullable();
            // The documents the answer drew on; a verified answer goes stale when one of them changes.
            $table->json('source_files')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();

            // Feedback. verdict: correct | corrected | wrong; null until someone judges the answer.
            $table->string('verdict', 20)->nullable();
            $table->text('corrected_answer')->nullable();
            // Free text for the host project (who judged it, from which screen, why). Not interpreted.
            $table->text('note')->nullable();
            $table->timestamp('judged_at')->nullable();
            $table->timestamp('stale_at')->nullable();
            $table->timestamps();

            $table->index(['collection', 'verdict']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rag_queries');
    }
};
