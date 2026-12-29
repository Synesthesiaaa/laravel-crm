<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('checkpoints')) {
            Schema::create('checkpoints', function (Blueprint $table): void {
                $table->id();
                $table->unsignedSmallInteger('year')->unique();
                $table->date('cutoff');
                $table->string('timezone', 64);
                $table->boolean('enabled')->default(false);
                $table->boolean('repeat_annually')->default(false);
                $table->dateTime('publish_at')->nullable();
                $table->unsignedBigInteger('published_run_id')->nullable();
                $table->unsignedBigInteger('test_run_id')->nullable();
                $table->dateTime('published_at')->nullable();
                $table->json('settings');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('checkpoint_runs')) {
            Schema::create('checkpoint_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('checkpoint_id')->constrained()->cascadeOnDelete();
                $table->string('status', 16)->default('building');
                $table->boolean('is_test')->default(false);
                $table->boolean('automatic')->default(false);
                $table->json('configuration');
                $table->unsignedBigInteger('cursor')->default(0);
                $table->dateTime('seeded_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'id']);
            });
        }

        if (! Schema::hasTable('checkpoint_user_summaries')) {
            Schema::create('checkpoint_user_summaries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('checkpoint_run_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('status', 16)->default('pending');
                $table->uuid('dispatch_token')->nullable();
                $table->dateTime('scheduled_at')->nullable();
                $table->dateTime('generated_at')->nullable();
                $table->dateTime('failed_at')->nullable();
                $table->string('failure_code', 80)->nullable();
                $table->dateTime('announced_at')->nullable();
                $table->unsignedSmallInteger('chapter_count')->default(0);
                $table->longText('snapshot')->nullable();
                $table->timestamps();
                $table->unique(['checkpoint_run_id', 'user_id']);
                $table->index(['user_id', 'status', 'checkpoint_run_id'], 'checkpoint_archive_index');
                $table->index(['checkpoint_run_id', 'status', 'scheduled_at', 'id'], 'checkpoint_work_index');
                $table->index(['checkpoint_run_id', 'announced_at', 'id'], 'checkpoint_announcements_index');
            });
        }

        if (! Schema::hasTable('checkpoint_engagements')) {
            Schema::create('checkpoint_engagements', function (Blueprint $table): void {
                $table->foreignId('checkpoint_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('checkpoint_run_id')->nullable();
                $table->uuid('notification_id')->nullable();
                $table->unsignedSmallInteger('chapter')->default(0);
                $table->dateTime('opened_at')->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->dateTime('dismissed_at')->nullable();
                $table->timestamps();
                $table->primary(['checkpoint_id', 'user_id']);
            });
        }

        if (! Schema::hasColumn('telephony_call_histories', 'human_answered')) {
            Schema::table('telephony_call_histories', function (Blueprint $table): void {
                $table->boolean('human_answered')->nullable();
            });
        }
        $this->addIndexIfMissing('telephony_call_histories', ['crm_user_id', 'call_started_at'], 'checkpoint_calls_user_period');
        $this->addIndexIfMissing('telephony_call_histories', ['crm_user_id', 'call_date'], 'checkpoint_calls_user_report_period');
        $this->addIndexIfMissing('agent_capture_records', ['user_id', 'created_at'], 'checkpoint_captures_user_period');
        $this->addIndexIfMissing('lead_imports', ['uploaded_by_user_id', 'finished_at'], 'checkpoint_imports_user_period');
        $this->addIndexIfMissing('email_campaigns', ['created_by_user_id', 'completed_at'], 'checkpoint_email_user_period');
        $this->addIndexIfMissing('lead_import_rows', ['record_id'], 'checkpoint_import_receipt_record');
    }

    public function down(): void
    {
        Schema::table('lead_import_rows', fn (Blueprint $table) => $table->dropIndex('checkpoint_import_receipt_record'));
        $this->dropOwnerIndex('email_campaigns', 'created_by_user_id', 'checkpoint_email_user_period');
        $this->dropOwnerIndex('lead_imports', 'uploaded_by_user_id', 'checkpoint_imports_user_period');
        $this->dropOwnerIndex('agent_capture_records', 'user_id', 'checkpoint_captures_user_period');
        Schema::table('telephony_call_histories', function (Blueprint $table): void {
            $table->dropIndex('checkpoint_calls_user_period');
            $table->dropIndex('checkpoint_calls_user_report_period');
            $table->dropColumn('human_answered');
        });
        Schema::dropIfExists('checkpoint_engagements');
        Schema::dropIfExists('checkpoint_user_summaries');
        Schema::dropIfExists('checkpoint_runs');
        Schema::dropIfExists('checkpoints');
    }

    private function addIndexIfMissing(string $table, array $columns, string $name): void
    {
        if (! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
        }
    }

    private function dropOwnerIndex(string $table, string $column, string $name): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $hasSupportingIndex = collect(Schema::getIndexes($table))
                ->contains(fn (array $index) => $index['name'] !== $name && ($index['columns'][0] ?? null) === $column);
            if (! $hasSupportingIndex) {
                // InnoDB can replace an implicit foreign-key index when a covering index is added.
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column, $table.'_'.$column.'_foreign'));
            }
        }
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
    }
};
