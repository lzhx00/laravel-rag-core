<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rag_queries', function (Blueprint $table) {
            // The question a confirmed answer is found by, when whoever confirmed it gave one; null
            // means the question as it was asked.
            $table->text('verified_question')->nullable()->after('corrected_answer');
        });
    }

    public function down(): void
    {
        Schema::table('rag_queries', function (Blueprint $table) {
            $table->dropColumn('verified_question');
        });
    }
};
