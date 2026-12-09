<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Esquema de categorías (módulo «Categorías»): reglas con las que se asigna la
 * categoría de una sucursal (`target = branch`, un solo renglón) o de un
 * colaborador (`target = employee`, el «General» y los que se definan por puesto).
 *
 * `levels` = lista ordenada de niveles `{key, label, color, conditions[]}`; cada
 * condición es `{metric, op, value}`. Gana el primer nivel cuyas condiciones se
 * cumplen TODAS; el último nivel no lleva condiciones (es «el resto»).
 *
 * @property int $id
 * @property string $target
 * @property string $name
 * @property string|null $description
 * @property list<string>|null $positions
 * @property bool $is_default
 * @property bool $is_active
 * @property int $sort_order
 * @property list<array{key:string,label:string,color:string,conditions:list<array{metric:string,op:string,value:float|int}>}> $levels
 */
class CategoryScheme extends Model
{
    public const TARGET_BRANCH = 'branch';

    public const TARGET_EMPLOYEE = 'employee';

    protected $fillable = ['target', 'name', 'description', 'positions', 'is_default', 'is_active', 'sort_order', 'levels', 'updated_by'];

    protected function casts(): array
    {
        return [
            'positions' => 'array',
            'levels' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
