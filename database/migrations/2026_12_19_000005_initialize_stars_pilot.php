<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $timestamps = ['created_at' => now('UTC'), 'updated_at' => now('UTC')];
            $id = DB::table('stars_classes')->insertGetId($timestamps + [
                'code' => '7G-2026', 'name' => '7-Г', 'teacher_user_id' => config('stars.teacher'),
                'bot_key' => config('stars.bot'),
            ], 'class_id');
            $common = $timestamps + ['class_id' => $id];
            DB::table('stars_human_terms')->insert($common + ['year_start' => 2026, 'term_no' => 1]);
            $semester = DB::table('stars_semesters')->insertGetId($common + [
                'name' => 'І семестр 2026/27', 'starts_at' => '2026-08-31 21:00:00',
            ]);
            $event = DB::table('stars_wheel_events')->insertGetId($common + [
                'semester_id' => $semester, 'status' => 'draft', 'name' => 'Колесо фортуни · 21.12.2026',
            ]);
            // UTC. Draft only, the teacher must set and approve the window in step 2.
            DB::table('stars_exchanges')->insert($common + [
                'event_id' => $event, 'status' => 'draft', 'opens_at' => '2026-12-21 08:00:00',
                'closes_at' => '2026-12-21 14:00:00', 'remind_at' => '2026-12-21 11:00:00', 'ticket_price' => 30,
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $id = DB::table('stars_classes')->where('code', '7G-2026')->value('class_id');
            if (! $id) {
                return;
            }
            if (DB::table('stars_actions')->where('class_id', $id)->exists()
                || DB::table('stars_students')->where('class_id', $id)->exists()) {
                throw new RuntimeException('Cannot remove a populated Stars class.');
            }
            foreach (['exchanges', 'wheel_events', 'semesters', 'human_terms', 'classes'] as $name) {
                DB::table("stars_$name")->where('class_id', $id)->delete();
            }
        });
    }
};
