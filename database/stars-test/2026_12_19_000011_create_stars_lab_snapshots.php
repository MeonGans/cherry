<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        abort_unless(config('stars.lab') && config('stars.bot') === 'stars_test', 403);
        Schema::create('stars_lab_snapshots', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('class_id')->index();
            $table->string('name', 100);
            $table->boolean('automatic');
            $table->dateTime('created_at');
            $table->dateTime('lab_time');
            $table->string('event')->nullable();
            $table->unsignedInteger('tickets');
            $table->unsignedBigInteger('prizes');
            $table->unsignedInteger('spins');
            $table->longText('payload');
        });
    }

    public function down(): void
    {
        abort_unless(config('stars.lab') && config('stars.bot') === 'stars_test', 403);
        Schema::dropIfExists('stars_lab_snapshots');
    }
};
