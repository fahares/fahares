<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The statement model's core tables (backlog item 206, step 14.790; docs/plans/statement-model.md, section 5).
     * Three layers: an attestation is what one speaker said in one place, a statement is one value of one property of
     * one entity (computed from the attestations behind it), a judgement is what a reviewer decided about a statement.
     * Nothing reads or writes these tables yet: they stay empty until phase 2, and no existing table is touched.
     */
    public function up(): void
    {
        // One narrow row for every thing a statement can be about or point to, of any type.
        Schema::create('entities', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            // the row of the type's own table (manuscripts.id, people.id, ...); null for a type that has no table
            $table->unsignedBigInteger('record_id')->nullable();
            // a merge is this one column: no attestation is moved or rewritten, so clearing it undoes the merge
            $table->foreignId('merged_into_id')->nullable()->constrained('entities')->nullOnDelete();
            // staleness: the projection is behind while projected_version < statements_version
            $table->unsignedBigInteger('statements_version')->default(0);
            $table->unsignedBigInteger('projected_version')->default(0);
            $table->timestamps();

            $table->unique(['type', 'record_id']);
        });

        // A property's row, kept in step with the registry in code (App\Statements\Registry).
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('value_type', 30);
            $table->string('cardinality', 20);
            $table->boolean('absence_meaningful')->default(false);
            // legacy: the columns are the data; shadow: statements are built and compared; live: columns are a projection
            $table->string('stage', 10)->default('legacy');
            $table->boolean('is_core')->default(true);
            $table->timestamps();
        });

        Schema::create('attestations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            // where it was said: the entry, or a source with a typed address, or only the citation as written
            $table->foreignId('source_entry_id')->nullable()->constrained('source_entries')->nullOnDelete();
            $table->foreignId('source_id')->nullable()->constrained('sources')->nullOnDelete();
            $table->unsignedSmallInteger('cite_volume')->nullable();
            $table->unsignedInteger('cite_page')->nullable();
            $table->unsignedInteger('cite_entry')->nullable();
            $table->text('citation_raw')->nullable();
            // what it is about: with an entry, which thing of the entry (the record itself, its work, a person named);
            // without one (a user, a reviewer, an inference), the entity itself
            $table->string('about', 12)->default('record');
            $table->foreignId('subject_entity_id')->nullable()->constrained('entities')->restrictOnDelete();
            $table->foreignId('property_id')->constrained('properties')->restrictOnDelete();
            $table->string('stance', 8)->default('asserts');

            $this->valueColumns($table);

            $table->text('raw_text')->nullable();
            // the speaker's own doubt
            $table->string('certainty', 10)->nullable();
            $table->string('hedge_raw', 60)->nullable();
            // attestations of one entry that are each other's «or»
            $table->unsignedInteger('alt_group')->nullable();
            $table->foreignId('via_attestation_id')->nullable()->constrained('attestations')->nullOnDelete();
            $table->foreignId('replaces_id')->nullable()->constrained('attestations')->nullOnDelete();
            // who or what read this from the text
            $table->string('method', 20);
            $table->string('reader', 60)->nullable();
            $table->unsignedTinyInteger('reading_confidence')->nullable();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('note_text_id')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('suggestion_id')->nullable()->constrained('field_suggestions')->nullOnDelete();
            // the statement this attestation stands behind now; computed, never written by hand
            $table->unsignedBigInteger('statement_id')->nullable();
            $table->timestamp('retracted_at')->nullable();
            $table->timestamps();

            $table->index(['subject_entity_id', 'property_id']);
            $table->index('statement_id');
        });

        Schema::create('statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_entity_id')->constrained('entities')->restrictOnDelete();
            $table->foreignId('property_id')->constrained('properties')->restrictOnDelete();

            $this->valueColumns($table, keyed: true);

            // everything below is current state, rebuilt from the attestations and the judgements
            $table->string('status', 12)->default('candidate');
            $table->boolean('preferred')->default(false);
            $table->string('basis', 12)->nullable();
            $table->json('support')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            // a statement keeps its id through a rebuild: it is found again by this key
            $table->unique(['subject_entity_id', 'property_id', 'value_key']);
        });

        foreach (['attestation' => 'attestations', 'statement' => 'statements'] as $owner => $owners) {
            Schema::create("{$owner}_qualifiers", function (Blueprint $table) use ($owner, $owners) {
                $table->id();
                $table->foreignId("{$owner}_id")->constrained($owners)->cascadeOnDelete();
                // part, role_label, time, place, label, order, kind: defined once for all properties
                $table->string('qualifier', 30);
                $table->foreignId('value_entity_id')->nullable()->constrained('entities')->restrictOnDelete();
                $table->string('value_text', 600)->nullable();
                $table->string('value_term', 100)->nullable();
                $table->decimal('value_number', 20, 4)->nullable();
                $table->integer('value_from')->nullable();
                $table->integer('value_to')->nullable();
                $table->string('raw_text', 600)->nullable();

                $table->index(["{$owner}_id", 'qualifier']);
            });
        }

        // Append-only: a decision is a new row, and undoing one is another row that points at it.
        Schema::create('judgements', function (Blueprint $table) {
            $table->id();
            // where the decision sits now; null while it needs review (its attestations fell into two statements)
            $table->foreignId('statement_id')->nullable()->constrained('statements')->nullOnDelete();
            $table->string('verdict', 12);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('suggestion_id')->nullable()->constrained('field_suggestions')->nullOnDelete();
            $table->foreignId('undoes_id')->nullable()->constrained('judgements')->nullOnDelete();
            // the statement that was the effective one until this decision
            $table->foreignId('previous_statement_id')->nullable()->constrained('statements')->nullOnDelete();
            // set by a rebuild that could not carry the decision over on its own (question 12 of the plan)
            $table->boolean('needs_review')->default(false);
            $table->string('review_why', 40)->nullable();
            $table->timestamps();
        });

        // The attestations the reviewer saw when deciding: after a rebuild the judgement follows them.
        Schema::create('judgement_attestations', function (Blueprint $table) {
            $table->foreignId('judgement_id')->constrained('judgements')->cascadeOnDelete();
            $table->foreignId('attestation_id')->constrained('attestations')->cascadeOnDelete();
            $table->primary(['judgement_id', 'attestation_id']);
        });

        // One judgement may answer several suggestions (two users asked for the same merge).
        Schema::create('judgement_suggestions', function (Blueprint $table) {
            $table->foreignId('judgement_id')->constrained('judgements')->cascadeOnDelete();
            $table->foreignId('suggestion_id')->constrained('field_suggestions')->cascadeOnDelete();
            $table->primary(['judgement_id', 'suggestion_id']);
        });
    }

    public function down(): void
    {
        foreach (['judgement_suggestions', 'judgement_attestations', 'judgements', 'statement_qualifiers',
            'attestation_qualifiers', 'statements', 'attestations', 'properties', 'entities'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** The typed value, the same on an attestation and on a statement (section 5.3 of the plan). */
    private function valueColumns(Blueprint $table, bool $keyed = false): void
    {
        $table->foreignId('value_entity_id')->nullable()->constrained('entities')->restrictOnDelete();
        $table->string('value_text', 1000)->nullable();
        $table->unsignedBigInteger('value_text_id')->nullable();
        $table->string('value_term', 100)->nullable();
        $table->decimal('value_number', 20, 4)->nullable();
        // a date, in the shape of App\Support\DateSpan
        $table->integer('value_from')->nullable();
        $table->integer('value_to')->nullable();
        $table->integer('value_start_to')->nullable();
        $table->integer('value_end_from')->nullable();
        $table->string('value_kind', 10)->nullable();
        $table->json('value_json')->nullable();
        // empty: the source's language; «und»: a value that has no language (a shelfmark)
        $table->string('value_lang', 8)->nullable();
        // the normal form of the value and its qualifiers: attestations with one key stand behind one statement
        // (on an attestation it is filled when the value is read; a statement always has one)
        $keyed ? $table->string('value_key', 190) : $table->string('value_key', 190)->nullable();
    }
};
