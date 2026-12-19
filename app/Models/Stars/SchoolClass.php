<?php

namespace App\Models\Stars;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

// Only the PAT is class-scoped. Browser authentication stays with CherryCamp's admin.auth.
final class SchoolClass extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'stars_classes';

    protected $primaryKey = 'class_id';

    protected $hidden = ['teacher_user_id', 'bot_key'];

    public function rows(string $table): Builder
    {
        return DB::table("stars_$table")->where('class_id', $this->getKey());
    }

    public function activeStudents(): Builder
    {
        return $this->rows('students')->where('is_active', 1)->whereIn('id',
            $this->rows('memberships')->whereNull('left_at')->select('student_id'));
    }

    public function term(): object
    {
        return $this->rows('human_terms')->orderByDesc('year_start')->orderByDesc('term_no')->first() ?? abort(409);
    }

    public function fields(): array
    {
        $now = now('UTC');

        return ['class_id' => $this->getKey(), 'created_at' => $now, 'updated_at' => $now];
    }
}
