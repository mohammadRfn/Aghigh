<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | Ticketing tables. Run as the migrator (`make migrate`). Ids of other modules (requester_id, assigned_agent_id,
 | author_id, closed_by_id) are plain indexed uuid columns without foreign keys (ADR 0001); only the intra-module
 | foreign key from ticket_entries to tickets exists. New tables, so plain CREATE INDEX.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Human-readable ticket numbers: one row, incremented inside the creating transaction (the row lock serializes
        // creators; a rollback rolls the number back, so there are no gaps).
        Schema::create('ticket_counters', function (Blueprint $table): void {
            $table->string('name', 32)->primary();
            $table->bigInteger('value')->default(0);
        });
        DB::table('ticket_counters')->insert(['name' => 'tickets', 'value' => 0]);

        Schema::create('tickets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->bigInteger('number')->unique();
            $table->uuid('requester_id');
            $table->string('requester_role', 16);
            $table->string('requester_email', 254)->nullable(); // snapshot for staff, never shown to the requester's peers
            $table->string('client_request_id', 64);
            $table->string('subject', 200);
            $table->string('category', 16);
            $table->string('priority', 16);
            $table->string('status', 16);
            $table->uuid('assigned_agent_id')->nullable();
            $table->string('assigned_agent_email', 254)->nullable();
            $table->bigInteger('last_seq')->default(0);
            $table->timestampTz('first_response_due_at', 6)->nullable();
            $table->timestampTz('first_responded_at', 6)->nullable();
            $table->timestampTz('last_activity_at', 6);
            $table->timestampTz('resolved_at', 6)->nullable();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->uuid('closed_by_id')->nullable();
            $table->string('closed_by_role', 16)->nullable();
            $table->smallInteger('rating')->nullable();
            $table->string('rating_comment', 500)->nullable();
            $table->timestampTz('rated_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->index(['requester_id', 'id'], 'tickets_requester_list_idx');
            $table->index(['assigned_agent_id', 'id'], 'tickets_agent_list_idx');
            $table->index(['status', 'id'], 'tickets_status_list_idx');
            $table->unique(['requester_id', 'client_request_id'], 'tickets_requester_client_request_unique');
        });

        // Auto-close sweep: resolved tickets in resolution order.
        DB::statement("CREATE INDEX tickets_resolved_sweep_idx ON tickets (resolved_at) WHERE status = 'resolved'");
        // Staff queue: unassigned, still active.
        DB::statement("CREATE INDEX tickets_unassigned_queue_idx ON tickets (id) WHERE assigned_agent_id IS NULL AND status IN ('open', 'pending')");

        Schema::create('ticket_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->bigInteger('seq');
            $table->string('kind', 8);
            $table->boolean('is_internal')->default(false);
            $table->uuid('author_id')->nullable();
            $table->string('author_role', 16)->nullable();
            $table->text('body')->nullable();
            $table->string('event', 32)->nullable();
            $table->json('meta')->nullable();
            $table->string('client_message_id', 64)->nullable();
            $table->timestampTz('created_at', 6);
            $table->unique(['ticket_id', 'seq'], 'ticket_entries_ticket_seq_unique');
            $table->unique(['ticket_id', 'client_message_id'], 'ticket_entries_client_id_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE tickets ADD CONSTRAINT tickets_status_check CHECK (status IN ('open', 'pending', 'resolved', 'closed'))");
            DB::statement("ALTER TABLE tickets ADD CONSTRAINT tickets_priority_check CHECK (priority IN ('low', 'normal', 'high', 'urgent'))");
            DB::statement("ALTER TABLE tickets ADD CONSTRAINT tickets_category_check CHECK (category IN ('order', 'payment', 'account', 'product', 'technical', 'other'))");
            DB::statement("ALTER TABLE tickets ADD CONSTRAINT tickets_requester_role_check CHECK (requester_role IN ('customer', 'admin'))");
            DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_last_seq_check CHECK (last_seq >= 0)');
            DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_rating_check CHECK (rating IS NULL OR rating BETWEEN 1 AND 5)');
            DB::statement("ALTER TABLE tickets ADD CONSTRAINT tickets_closed_has_time CHECK (status <> 'closed' OR closed_at IS NOT NULL)");
            DB::statement("ALTER TABLE ticket_entries ADD CONSTRAINT ticket_entries_kind_check CHECK (kind IN ('message', 'note', 'event'))");
            DB::statement('ALTER TABLE ticket_entries ADD CONSTRAINT ticket_entries_seq_check CHECK (seq >= 1)');
            DB::statement("ALTER TABLE ticket_entries ADD CONSTRAINT ticket_entries_note_internal CHECK (kind <> 'note' OR is_internal)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_entries');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ticket_counters');
    }
};
