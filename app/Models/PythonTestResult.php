<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PythonTestResult extends Model
{
    public const CLASSES = ['9-А', '9-Б', '9-В', '9-Д', '9-Е'];

    public const SUBGROUPS = [1, 2];

    protected $fillable = [
        'attempt_id', 'student_name', 'school_class', 'subgroup', 'score', 'total', 'duration_seconds', 'answers',
    ];

    protected $casts = [
        'answers' => 'array',
    ];

    public function getGradeAttribute(): float
    {
        return 12 * $this->score / $this->total;
    }

    public function getDurationAttribute(): string
    {
        if ($this->duration_seconds === null) {
            return '—';
        }

        return sprintf('%d хв %02d с', intdiv($this->duration_seconds, 60), $this->duration_seconds % 60);
    }
}
