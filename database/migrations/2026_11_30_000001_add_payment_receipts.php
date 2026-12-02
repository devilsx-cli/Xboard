<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_payment_receipt', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('order_id')->index();
            $table->string('trade_no', 36);
            $table->unsignedInteger('payment_id');
            $table->string('callback_no');
            $table->unsignedBigInteger('amount')->nullable();
            $table->string('state', 16);
            $table->string('reason')->nullable();
            $table->unsignedInteger('received_at');
            $table->unsignedInteger('resolved_at')->nullable();
            $table->unsignedInteger('resolved_by')->nullable();
            $table->string('resolution')->nullable();
            $table->unique(['payment_id', 'callback_no']);
            $table->index(['state', 'id']);
        });
        Schema::table('v2_order', function (Blueprint $table) {
            $table->unsignedInteger('cancelled_at')->nullable();
            $table->string('cancel_source', 16)->nullable();
            $table->unsignedInteger('cancel_plan_id')->nullable();
            $table->bigInteger('cancel_expired_at')->nullable();
            $table->index(['payment_id', 'callback_no'], 'order_payment_callback_idx');
        });
        Schema::table('v2_ticket', fn (Blueprint $t) => $t->index(['user_id', 'created_at'], 'ticket_user_created_idx'));
        Schema::table('v2_commission_log', fn (Blueprint $t) => $t->index('user_id', 'commission_buyer_cap_idx'));
    }

    public function down(): void
    {
        Schema::table('v2_commission_log', fn (Blueprint $t) => $t->dropIndex('commission_buyer_cap_idx'));
        Schema::table('v2_ticket', fn (Blueprint $t) => $t->dropIndex('ticket_user_created_idx'));
        Schema::table('v2_order', fn (Blueprint $t) => $t->dropIndex('order_payment_callback_idx'));
        Schema::table('v2_order', fn (Blueprint $t) => $t->dropColumn(['cancelled_at', 'cancel_source', 'cancel_plan_id', 'cancel_expired_at']));
        Schema::dropIfExists('v2_payment_receipt');
    }
};
