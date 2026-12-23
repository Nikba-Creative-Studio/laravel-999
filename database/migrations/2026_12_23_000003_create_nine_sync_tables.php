<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nine_publications', function (Blueprint $table) {
            $table->string('payload_hash', 64)->nullable();
            $table->boolean('hidden_by_sync')->default(false);
        });
        Schema::create('nine_inventory', function (Blueprint $table) {
            $table->id();
            $table->string('account');
            $table->string('advert_id');
            $table->unique(['account', 'advert_id']);
            $table->string('catalog');
            $table->text('title')->nullable();
            $table->string('state')->nullable();
            $table->json('price')->nullable();
            $table->string('expires')->nullable();
            $table->timestamps();
        });
        Schema::create('nine_history', function (Blueprint $table) {
            $table->id();
            $table->string('account')->index();
            $table->string('source')->nullable();
            $table->string('advert_id')->nullable();
            $table->uuid('batch')->nullable()->index();
            $table->string('action', 32);
            $table->string('status', 16);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();
            $table->index(['account', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nine_history');
        Schema::dropIfExists('nine_inventory');
        Schema::table('nine_publications', function (Blueprint $table) {
            $table->dropColumn(['payload_hash', 'hidden_by_sync']);
        });
    }
};
