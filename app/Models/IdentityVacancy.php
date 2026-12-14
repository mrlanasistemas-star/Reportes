<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Nombre marcado como usuario VACANTE (no es una persona): tabla
 * `identity_vacancies`. Ver Identity\IdentityMergeService::markVacancy().
 */
class IdentityVacancy extends Model
{
    protected $fillable = ['normalized_name', 'name', 'branch_name', 'note', 'created_by'];
}
