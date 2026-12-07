<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per customer email (#13, #14/#16, #39): queued → sent (accepted by the mailer) or failed, or skipped (no
 * usable address). For the admin email status page. No address, subject, link or token is stored: only which
 * account, which kind of email and what happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('notification_id')->nullable()->unique();
            $table->string('type', 64);                       // e.g. "OrderReceived"
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('order_id')->nullable(); // for "Order received"; no constraint (orders may be pruned)
            $table->string('status', 16)->index();             // queued | sent | failed | skipped
            $table->string('mailer', 32)->nullable();          // the mailer that sent it (smtp, log …)
            $table->string('error', 500)->nullable();          // why it failed, with any address removed
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_deliveries');
    }
};
