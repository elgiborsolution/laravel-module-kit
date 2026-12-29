<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Source tables of the summary-bk report fixture (shaped like simamat's Summary BK Salesman data). An app's own
// tables; kind: report never migrates them. users.sales_id links a salesman's login to their row (scope.self).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('divisi_penjualans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32);
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->default('');
            $table->string('name');
            $table->string('mobile_no', 32)->nullable();
            $table->unsignedTinyInteger('type')->default(1);
            $table->string('status_txt', 32)->default('salesman_aktif');
            $table->foreignId('divisi_biaya_id')->nullable()->constrained('divisi_penjualans');
            $table->string('bank_account_no', 64)->nullable();
            $table->string('bank_name', 64)->nullable();
            $table->timestamps();
            $table->index(['type', 'status_txt']);
            $table->index('name');
        });
        Schema::create('sales_metas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_id')->constrained('sales');
            $table->string('nip', 32);
            $table->timestamps();
        });
        Schema::create('sales_exit_clearances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_id')->constrained('sales');
            $table->date('resigned_at');
            $table->timestamps();
            $table->index(['sales_id', 'resigned_at']);
        });
        Schema::create('sales_visit_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_id')->constrained('sales');
            $table->date('period_start');
            $table->string('period_end', 32)->nullable(); // legacy text date: detail `type: date` must survive bad and zero values
            $table->timestamps();
            $table->index(['sales_id', 'period_start']);
        });
        Schema::create('achievement_absence_bk_monthlies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_id')->constrained('sales');
            $table->date('tanggal');
            $table->decimal('nominal_bk', 18, 2)->default(0);
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->index(['sales_id', 'tanggal']);
        });
        Schema::create('achievement_omset_bk_monthlies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_id')->constrained('sales');
            $table->unsignedBigInteger('sales_visit_schedule_id')->default(0);
            $table->date('period_start');
            $table->decimal('total_target_nominal', 18, 2)->default(0);
            $table->decimal('total_achievement_nominal', 18, 2)->default(0);
            $table->integer('total_target_qty')->default(0);
            $table->integer('total_achievement_qty')->default(0);
            $table->timestamps();
            $table->index(['sales_id', 'period_start']);
        });
        Schema::create('ketentuan_bk_names', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedTinyInteger('type');
            $table->timestamps();
            $table->index('type');
        });
        Schema::create('achievement_category_bks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_id')->constrained('sales');
            $table->foreignId('sales_visit_schedule_id')->nullable()->constrained('sales_visit_schedules');
            $table->foreignId('ketentuan_name_id')->constrained('ketentuan_bk_names');
            $table->string('kelompok_produk', 64)->nullable();
            $table->string('customer_name')->nullable();
            $table->date('tanggal');
            $table->decimal('nominal_bk', 18, 3)->default(0); // 3 places: detail `type: money` rounds to 2
            $table->boolean('approved')->default(true);
            $table->timestamps();
            $table->index(['sales_id', 'tanggal']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['sales_id']);
            $table->dropColumn('sales_id');
        });
        foreach (['achievement_category_bks', 'ketentuan_bk_names', 'achievement_omset_bk_monthlies', 'achievement_absence_bk_monthlies',
            'sales_visit_schedules', 'sales_exit_clearances', 'sales_metas', 'sales', 'divisi_penjualans'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
