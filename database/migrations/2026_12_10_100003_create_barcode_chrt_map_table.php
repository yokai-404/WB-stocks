<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Соответствие «баркод из CSV → chrtId (ID размера) в WB».
        Schema::create('barcode_chrt_map', function (Blueprint $table) {
            $table->string('barcode', 64)->primary();
            $table->unsignedBigInteger('chrt_id')->index();
            $table->unsignedBigInteger('nm_id')->nullable();
            $table->string('vendor_code')->nullable();
            $table->timestamp('synced_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barcode_chrt_map');
    }
};
