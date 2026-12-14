<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cobertura de una vacante: `employee_id` cubrió `identity_vacancy_id` de
 * `starts_on` a `ends_on`. Ver Identity\IdentityMergeService::coverageFor().
 */
class IdentityVacancyCoverage extends Model
{
    protected $fillable = ['identity_vacancy_id', 'employee_id', 'starts_on', 'ends_on', 'note', 'created_by'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date'];

    public function vacancy(): BelongsTo
    {
        return $this->belongsTo(IdentityVacancy::class, 'identity_vacancy_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
