<?php

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The pilot inserted by 000005 does not exist during a SQL preview.
        if (DB::connection()->pretending()) {
            return;
        }

        DB::transaction(function () {
            Catalog::seed(SchoolClass::where('code', '7G-2026')->lockForUpdate()->firstOrFail());
        });
    }

    public function down(): void
    {
        // Catalog records belong to the step 2 tables and can already be referenced by spins or orders.
    }
};
