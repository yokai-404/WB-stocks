<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            // running | success | partial | failed | skipped
            $table->string('status', 16)->index();
            // normal | stale_fallback
            $table->string('mode', 24)->default('normal');
            $table->string('triggered_by', 16)->default('manual');
            $table->string('csv_path')->nullable();
            $table->timestamp('csv_modified_at')->nullable();
            $table->unsignedInteger('rows_total')->default(0);     // строк данных в файле
            $table->unsignedInteger('rows_valid')->default(0);     // уникальных баркодов принято
            $table->unsignedInteger('items_total')->default(0);    // товаров (chrtId) к отправке
            $table->unsignedInteger('items_sent')->default(0);
            $table->unsignedInteger('items_updated')->default(0);
            $table->unsignedInteger('items_failed')->default(0);
            $table->unsignedInteger('items_skipped')->default(0);  // нет в WB, плохие строки и т.п.
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
    }
};
