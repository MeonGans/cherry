<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('products')->whereNotNull('stars_event_id')->exists()) {
            throw new RuntimeException('Unexpected Stars stock in CherryCamp. Stop writes and reconcile.');
        }
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['stars_event_id']);
            $table->dropColumn('stars_event_id');
        });
    }

    public function down(): void
    {
        if (DB::table('stars_products')->exists()) {
            throw new RuntimeException('Cannot revert to a shared catalog with Stars stock.');
        }
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('stars_event_id')->nullable()->index();
        });
    }
};
