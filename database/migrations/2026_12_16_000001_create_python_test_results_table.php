<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('python_test_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('attempt_id')->unique();
            $table->string('student_name', 100);
            $table->string('school_class', 3);
            $table->unsignedTinyInteger('subgroup');
            $table->unsignedTinyInteger('score');
            $table->unsignedTinyInteger('total');
            $table->json('answers');
            $table->timestamps();

            $table->index(['school_class', 'subgroup', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('python_test_results');
    }
};
