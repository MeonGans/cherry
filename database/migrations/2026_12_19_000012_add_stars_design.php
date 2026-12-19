<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stars_collections', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
            // Checked together against class, collection and slot under the class lock.
            // Avoid a circular FK when restoring a lab snapshot.
            $table->unsignedBigInteger('cover_background_item_id')->nullable();
            $table->unsignedBigInteger('cover_avatar_item_id')->nullable();
            $table->unsignedInteger('design_version')->default(1);
        });
        Schema::table('stars_items', function (Blueprint $table) {
            $table->string('effect_key', 16)->default('none');
            $table->unsignedInteger('design_version')->default(1);
        });
        Schema::create('stars_appearances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_id');
            $table->foreign('class_id')->references('class_id')->on('stars_classes');
            $table->unsignedInteger('version');
            $table->unique(['class_id', 'version']);
            $table->string('theme_key', 16);
            $table->boolean('welcome_enabled');
            $table->string('welcome_title', 36)->nullable();
            $table->string('welcome_text', 80)->nullable();
            $table->string('welcome_path')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
        });
        Schema::create('stars_design_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('class_id');
            $table->foreign('class_id')->references('class_id')->on('stars_classes');
            $table->string('source', 24);
            $table->string('target', 16);
            $table->unsignedBigInteger('target_id');
            $table->index(['class_id', 'target', 'target_id']);
            $table->json('previous_json');
            $table->json('next_json');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['stars_design_changes', 'stars_appearances'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Keep Stars design history. Roll back the bindings and code instead.');
            }
        }
        Schema::drop('stars_design_changes');
        Schema::drop('stars_appearances');
        Schema::table('stars_items', fn (Blueprint $table) => $table->dropColumn(['effect_key', 'design_version']));
        Schema::table('stars_collections', fn (Blueprint $table) => $table->dropColumn([
            'is_active', 'cover_background_item_id', 'cover_avatar_item_id', 'design_version',
        ]));
    }
};
