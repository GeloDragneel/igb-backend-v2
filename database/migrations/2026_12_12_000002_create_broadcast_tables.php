<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Billing → Broadcast: SMS sent to clients through Brevo + the message templates
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('t_broadcast_sms')) {
            Schema::create('t_broadcast_sms', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('ca_id')->nullable();          // m_client_account.id (the business)
                $t->string('client_num', 50)->nullable();
                $t->string('client_name', 200)->nullable();
                $t->string('trade_name', 200)->nullable();
                $t->string('recipient', 20);                          // 639171234567 (Brevo: country code, no +)
                $t->text('message');
                $t->decimal('amount', 18, 2)->default(0);             // balance when it was sent
                $t->text('periods')->nullable();                      // service periods in the message
                $t->string('brevo_message_id', 64)->nullable();
                $t->string('status', 20)->default('queued');          // queued · sent · accepted · delivered · soft_bounce · hard_bounce · rejected · blocked · unsubscribed · replied · error
                $t->timestamp('status_at')->nullable();
                $t->string('error', 500)->nullable();
                $t->json('events')->nullable();                       // every status Brevo reported [{event, date, reason}]
                $t->unsignedBigInteger('sent_by')->nullable();
                $t->string('sent_by_name', 150)->nullable();
                $t->timestamps();
                $t->index('brevo_message_id');
                $t->index(['ca_id', 'created_at']);
                $t->index('status');
            });
        }
        if (!Schema::hasTable('m_broadcast_template')) {
            Schema::create('m_broadcast_template', function (Blueprint $t) {
                $t->id();
                $t->string('name', 100);
                $t->text('body');
                $t->boolean('is_default')->default(0);
                $t->timestamps();
            });
            DB::table('m_broadcast_template')->insert([
                ['name' => 'Billing reminder', 'is_default' => 1, 'created_at' => now(), 'updated_at' => now(),
                    'body' => "Good day {client}! This is a reminder from IGB Accounting that {business} has an outstanding balance of PHP {amount} for {periods}. Thank you!"],
                ['name' => 'Short reminder', 'is_default' => 0, 'created_at' => now(), 'updated_at' => now(),
                    'body' => "Hi {client}, {business} balance: PHP {amount}. Please settle at your earliest convenience. - IGB"],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_broadcast_sms');
        Schema::dropIfExists('m_broadcast_template');
    }
};
