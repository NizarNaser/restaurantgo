<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A card is now registered as a draft and only texted to the customer
     * once staff confirm it. Every SMS attempt is logged per card — the log
     * is both the audit trail staff see and what the per-phone/per-staff
     * rate limits count. Existing cards were already sent, so they default
     * to "confirmed".
     *
     * card_type: "bonus" (the card's percentage of each bill is credited to
     * its balance — every existing card) or "direct" (the percentage is
     * simply taken off the bill, no balance).
     */
    public function up(): void
    {
        Schema::table('discount_cards', function (Blueprint $table) {
            $table->string('status', 16)->default('confirmed');
            $table->string('card_type', 16)->default('bonus');
            $table->dateTime('confirmed_at')->nullable();
            $table->string('customer_country', 2)->nullable();
            $table->string('customer_locale', 10)->nullable();
        });

        Schema::create('discount_card_sms_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('discount_card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone', 20);
            $table->string('mode', 8); // dev|live
            $table->string('status', 16); // queued|sent|failed
            $table->string('provider_message_id', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['phone', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_card_sms_logs');

        Schema::table('discount_cards', function (Blueprint $table) {
            $table->dropColumn(['status', 'card_type', 'confirmed_at', 'customer_country', 'customer_locale']);
        });
    }
};
