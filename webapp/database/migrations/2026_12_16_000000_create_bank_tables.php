<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only mirror of the finalised question bank (bank/*.json).
 * The JSON files stay authoritative; `php artisan bank:import` rebuilds these tables.
 * No user data is stored on the server: progress lives in each student's browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_meta', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->longText('value');
        });
        Schema::create('subjects', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->boolean('official');
            $t->integer('position');
        });
        Schema::create('topics', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('subject_id')->index();
            $t->string('name');
            $t->text('note')->nullable();
            $t->integer('position');
        });
        Schema::create('subtopics', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('topic_id')->index();
            $t->string('name');
            $t->boolean('official');
            $t->integer('position');
        });
        Schema::create('sources', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('filename');
            $t->string('file_type');
            $t->string('document_kind')->nullable();
            $t->string('exam_session')->nullable();
            $t->string('source_family')->nullable();
            $t->text('description')->nullable();
            $t->text('answer_keys_present')->nullable();
            $t->integer('occurrences');
        });
        Schema::create('questions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->integer('position');
            $t->string('type');
            $t->string('subject_id')->index();
            $t->string('topic_id')->nullable()->index();
            $t->string('subtopic_id')->nullable()->index();
            $t->string('scoring_tier')->index();
            $t->string('answer_status')->index();
            $t->string('answer_confidence');
            $t->string('completeness');
            $t->string('shuffle_safety');
            $t->boolean('has_options');
            $t->integer('exam_sessions');
            $t->integer('occurrence_count');
            $t->integer('source_count');
            $t->string('variant_group')->nullable()->index();
            $t->text('stem');
            $t->longText('search_text');
            $t->longText('payload');   // the full canonical record, verbatim
        });
        Schema::create('question_tags', function (Blueprint $t) {
            $t->id();
            $t->string('question_id')->index();
            $t->string('tag')->index();          // subject, topic or subtopic id
            $t->boolean('is_primary');
        });
        Schema::create('question_sources', function (Blueprint $t) {
            $t->id();
            $t->string('question_id')->index();
            $t->string('source_id')->index();
        });
        Schema::create('occurrences', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('question_id')->index();
            $t->string('source_id')->index();
            $t->longText('payload');
        });
        Schema::create('media', function (Blueprint $t) {
            $t->string('id')->primary();          // bank-relative path, e.g. media/SRC-002/img-001.jpg
            $t->string('source_id');
            $t->string('role');
            $t->boolean('reveals_answer_marks');
            $t->boolean('missing');
        });
        Schema::create('import_issues', function (Blueprint $t) {
            $t->id();
            $t->string('record');
            $t->text('problem');
        });
    }

    public function down(): void
    {
        foreach (['import_issues', 'media', 'occurrences', 'question_sources', 'question_tags', 'questions', 'sources', 'subtopics', 'topics', 'subjects', 'bank_meta'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
