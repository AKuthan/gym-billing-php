<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('club_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained()->restrictOnDelete();
            $table->string('number', 32);
            $table->string('status', 16);
            $table->string('billing_reason', 32);
            $table->char('currency', 3);
            $table->bigInteger('subtotal_amount')->default(0);
            $table->bigInteger('tax_amount')->default(0);
            $table->bigInteger('total_amount')->default(0);
            $table->unsignedInteger('tax_rate_bps')->default(0);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('due_date');
            $table->string('idempotency_key')->unique();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->unique(['club_id', 'number']);
            $table->index(['club_id', 'status']);
            $table->index('member_id');
            $table->index('subscription_id');
            // The dunning sweeper looks for open invoices whose retry is due.
            $table->index(['status', 'next_attempt_at']);
        });

        // One cycle invoice per subscription and period, enforced by the database.
        // Partial, because plan-change invoices may share a period start with a cycle invoice.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX invoices_subscription_cycle_unique
            ON invoices (subscription_id, period_start)
            WHERE billing_reason = 'subscription_cycle'
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
