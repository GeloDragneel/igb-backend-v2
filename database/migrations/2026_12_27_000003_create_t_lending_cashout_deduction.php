<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lending → Cash-out → Deduction: a loan (paid from the cash-out) or an amount with remarks, pending until the cash-out */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_lending_cashout_deduction')) return;
        Schema::create('t_lending_cashout_deduction', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('investment_id')->index();
            $t->unsignedBigInteger('member_id')->nullable()->index();
            $t->unsignedBigInteger('loan_id')->nullable()->index();    // null = an amount with remarks
            $t->decimal('amount', 12, 2);
            $t->string('remarks', 255)->nullable();
            $t->string('status', 10)->default('pending');               // pending | applied
            $t->date('applied_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_lending_cashout_deduction');
    }
};
