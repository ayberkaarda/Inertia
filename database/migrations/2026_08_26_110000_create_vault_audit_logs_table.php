<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail for the Sprint Vault (docs/AUDIT.md C-3).
 *
 * Until now the only trace of a vault operation WAS the sprint_files row, and
 * DropboxController::destroy() deletes that row outright (there is no soft
 * delete). So the one event most worth investigating - a file disappearing -
 * was also the one that erased its own evidence.
 *
 * SHAPE DECISIONS
 *
 *  actor (user_id + user_name)
 *      user_id is a real foreign key so the log can be joined back to a live
 *      account, but it is nullable + nullOnDelete, and the display name is
 *      denormalised beside it. Deleting a user must not blank out who touched
 *      what; the name column keeps the row readable after the account is gone.
 *
 *  sprint_id / sprint_file_id: nullable + nullOnDelete, NEVER cascade
 *      This is the whole point of the table. A cascade would destroy the audit
 *      row together with the file it documents, which is exactly the hole
 *      being closed. nullOnDelete is preferred over "no foreign key at all"
 *      because while the target still exists the pointer is guaranteed valid
 *      (no dangling id that silently joins to a recycled row); once it is
 *      gone the pointer simply becomes NULL and the denormalised columns
 *      below carry the story.
 *
 *  file_name / file_path / file_size denormalised
 *      Direct consequence of nullOnDelete: a delete audit row loses its
 *      sprint_file_id the instant the file row is removed. Without a snapshot
 *      of the name, path and size, the surviving row would say "somebody
 *      deleted something", which is not an audit trail. file_path also lets
 *      an investigator reconcile the log against what the orphan sweeper
 *      finds on disk.
 *
 *  ip_address / user_agent
 *      "Who did what" is not enough for the questions this table exists to
 *      answer - a shared or hijacked session looks identical to the legitimate
 *      owner unless the source is recorded. 45 chars covers IPv6 including
 *      IPv4-mapped form. Both are nullable: queue and console contexts have
 *      neither, and refusing to log then would be worse than logging partial.
 *
 *  created_at only (no updated_at)
 *      Audit rows are append-only; an updated_at column would imply they can
 *      be edited. The model sets UPDATED_AT = null to match.
 *
 * INDEXES
 *      (sprint_id, created_at) - "show this sprint's vault history, newest
 *      first", the natural investigation entry point.
 *      (user_id, created_at)   - "what did this account touch, and when",
 *      the account-compromise entry point.
 *      action                  - low cardinality on its own but useful as a
 *      filter combined with the range scans above.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_audit_logs', function (Blueprint $table) {
            $table->id();

            // upload | download | delete (App\Models\VaultAuditLog::ACTIONS)
            $table->string('action', 16);

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable();

            $table->foreignId('sprint_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sprint_file_id')->nullable()->constrained()->nullOnDelete();

            $table->string('file_name');
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();

            $table->timestamp('created_at')->nullable();

            $table->index(['sprint_id', 'created_at'], 'vault_audit_logs_sprint_id_created_at_index');
            $table->index(['user_id', 'created_at'], 'vault_audit_logs_user_id_created_at_index');
            $table->index('action', 'vault_audit_logs_action_index');
        });
    }

    /**
     * The MySQL errno 1553 trap documented in
     * 2026_08_26_090100_add_unique_constraints_to_pivot_tables does not apply
     * here: nothing is dropped piecemeal. The composite indexes whose leftmost
     * column is a foreign key column live INSIDE this table, and down() drops
     * the whole table, taking its foreign keys and indexes with it in one
     * statement. No index can be "still needed by a foreign key" afterwards.
     */
    public function down(): void
    {
        Schema::dropIfExists('vault_audit_logs');
    }
};
