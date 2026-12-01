<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// VAT Management Dashboard: attachments of each adjustment log (S3 VAT_Management/{log_id}-{name})
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('t_vat_management_log_files')) {
            Schema::create('t_vat_management_log_files', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('log_id')->index();          // t_vat_management_logs.id
                $t->unsignedBigInteger('employee_id')->default(0);
                $t->string('file_name', 255);
                $t->string('path', 500);                            // S3 key
                $t->unsignedBigInteger('size')->default(0);
                $t->timestamp('timestamp')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_vat_management_log_files');
    }
};
