<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_run_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')->constrained('sync_runs')->cascadeOnDelete();
            $table->string('level', 8);            // error | warning | info
            $table->string('code', 40);
            $table->unsignedInteger('line')->nullable();
            $table->string('barcode', 64)->nullable();
            $table->unsignedBigInteger('chrt_id')->nullable();
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['sync_run_id', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_run_issues');
    }
};
