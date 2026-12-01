<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The credit ledger (ADR 0011): append-only, one row for each change of credits. The database
 * itself refuses a row of the wrong shape, a second hold, release or charge for one generation,
 * a second purchase with one key, and any update or delete.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('credit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type');
            // Money: signed bigint nanodollars (ADR 0002). The sign follows the type.
            $table->bigInteger('amount');
            // Null only for a purchase. With user_id, it ties the entry to the owner of the generation.
            $table->uuid('generation_id')->nullable();
            $table->foreign(['generation_id', 'user_id'])
                ->references(['id', 'user_id'])
                ->on('generations')
                ->restrictOnDelete();
            // The charges row of a charge entry, and only of one.
            $table->foreignId('charge_id')->nullable()->unique()->constrained()->restrictOnDelete();
            // The key of a purchase: a double submit of the purchase form cannot buy twice.
            $table->string('idempotency_key')->nullable()->unique();
            $table->timestamp('created_at')->nullable();

            // One hold, one release and one charge for each generation.
            $table->unique(['generation_id', 'type']);
            // The balance sums the entries of one user; a foreign key adds no index on Postgres.
            $table->index('user_id');
        });

        DB::statement(<<<'SQL'
            alter table credit_entries
                add constraint credit_entries_type_check
                    check (type in ('purchase', 'hold', 'release', 'charge')),
                add constraint credit_entries_link_check
                    check (
                        (type = 'purchase' and idempotency_key is not null and generation_id is null)
                        or (type <> 'purchase' and generation_id is not null and idempotency_key is null)
                    ),
                add constraint credit_entries_charge_id_check
                    check ((type = 'charge') = (charge_id is not null)),
                add constraint credit_entries_sign_check
                    check (case type
                        when 'purchase' then amount > 0
                        when 'release' then amount > 0
                        when 'hold' then amount < 0
                        when 'charge' then amount <= 0
                    end)
            SQL);

        DB::unprepared(<<<'SQL'
            -- Or replace: migrate:fresh drops the tables, not the functions.
            create or replace function credit_entries_refuse_change() returns trigger as $$
            begin
                raise exception 'credit_entries is append-only: % of entry % refused', tg_op, old.id;
            end;
            $$ language plpgsql;

            create trigger credit_entries_append_only
                before update or delete on credit_entries
                for each row execute function credit_entries_refuse_change();
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_entries');
        DB::unprepared('drop function if exists credit_entries_refuse_change()');
    }
};
