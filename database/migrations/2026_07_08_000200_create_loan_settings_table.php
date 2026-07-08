<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('default_currency_code', 10)->default('INR');
            $table->decimal('default_loan_amount', 15, 2)->default(6000);
            $table->decimal('minimum_loan_amount', 15, 2)->default(1);
            $table->decimal('maximum_loan_amount', 15, 2)->nullable();
            $table->unsignedInteger('default_installments')->default(3);
            $table->boolean('approval_required')->default(true);
            $table->string('default_payment_method', 40)->default('salary_deduction');
            $table->string('treasury_account', 120)->nullable();
            $table->string('loan_account', 120)->nullable();
            $table->string('journal', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_settings');
    }
};
