<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nine_publications', function (Blueprint $table) {
            $table->string('reference', 64)->primary();
            $table->string('account');
            $table->string('source');
            $table->string('catalog');
            $table->string('advert_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nine_publications');
    }
};
