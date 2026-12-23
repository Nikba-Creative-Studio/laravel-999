<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('nine_publications')->useWritePdo()->select('account', 'advert_id')
            ->whereNotNull('advert_id')->groupBy('account', 'advert_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new LogicException('Duplicate 999.md links. Resolve duplicate account / advert_id pairs before migrating. No links were removed.');
        }

        if (DB::getDriverName() === 'sqlsrv') {
            // SQL Server includes null values in unfiltered unique indexes.
            $table = DB::connection()->getQueryGrammar()->wrapTable('nine_publications');
            DB::statement("CREATE UNIQUE INDEX nine_account_advert_unique ON $table (account, advert_id) WHERE advert_id IS NOT NULL");

            return;
        }

        Schema::table('nine_publications', function (Blueprint $table) {
            $table->unique(['account', 'advert_id'], 'nine_account_advert_unique');
        });
    }

    public function down(): void
    {
        Schema::table('nine_publications', function (Blueprint $table) {
            $table->dropUnique('nine_account_advert_unique');
        });
    }
};
