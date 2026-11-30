<?php

namespace App\Services\ChatManager;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Periodo y filtros de Mesa de Control que Reportes acepta y reenvía a Chat
 * Manager (contrato docs/mesa-de-control.md §5). Es una lista BLANCA: cualquier
 * otro parámetro de la URL se descarta y nunca llega a Chat Manager.
 *
 * - period: day | week | month | range (por defecto week).
 * - date (YYYY-MM-DD): ancla de day/week/month.
 * - from/to: solo con range, máximo 366 días.
 * - analyst, department (enteros), branch, product, type (texto), outcome.
 * - Detalle (drill-down): metric, cursor (opaco) y limit 1–100.
 */
final class ControlDeskQuery
{
    public const PERIODS = ['day', 'week', 'month', 'range'];

    public const OUTCOMES = ['approved', 'rejected', 'cancelled'];

    public const DEFAULT_PERIOD = 'week';

    public const MAX_RANGE_DAYS = 366;

    public const METRIC_PATTERN = '/^(processed|approved|rejected|cancelled|without_outcome|administrative|received|final_pending|day:\d{4}-\d{2}-\d{2})$/';

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $detail = false): array
    {
        $rules = [
            'period' => ['nullable', 'in:'.implode(',', self::PERIODS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:period,range'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:period,range', 'after_or_equal:from'],
            'analyst' => ['nullable', 'integer', 'min:1'],
            'department' => ['nullable', 'integer', 'min:1'],
            'branch' => ['nullable', 'string', 'max:160'],
            'product' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', 'string', 'max:160'],
            'outcome' => ['nullable', 'in:'.implode(',', self::OUTCOMES)],
        ];

        if ($detail) {
            $rules += [
                'metric' => ['nullable', 'string', 'regex:'.self::METRIC_PATTERN],
                'cursor' => ['nullable', 'string', 'max:1024'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            ];
        }

        return $rules;
    }

    /**
     * Filtros validados y limpios (sin vacíos) listos para la API.
     *
     * @return array<string, string|int>
     *
     * @throws ValidationException si algún valor no es válido.
     */
    public static function validated(Request $request, bool $detail = false): array
    {
        $input = $request->only(array_keys(self::rules($detail)));
        $validator = Validator::make($input, self::rules($detail), self::messages(), self::attributes());
        $validator->after(function ($v) use ($input) {
            if (($input['period'] ?? null) === 'range' && ! empty($input['from']) && ! empty($input['to'])) {
                try {
                    $days = CarbonImmutable::parse($input['from'])->diffInDays(CarbonImmutable::parse($input['to']));
                    if ($days + 1 > self::MAX_RANGE_DAYS) {
                        $v->errors()->add('to', 'El rango no puede pasar de '.self::MAX_RANGE_DAYS.' días.');
                    }
                } catch (\Throwable) {
                    // El formato ya lo reporta date_format.
                }
            }
        });

        return self::clean($validator->validate());
    }

    /**
     * Igual que validated(), pero descarta en silencio lo inválido (para abrir la
     * página con la URL que se haya compartido sin romperla).
     *
     * @return array<string, string|int>
     */
    public static function lenient(Request $request): array
    {
        $out = [];
        foreach (array_keys(self::rules()) as $key) {
            $value = $request->query($key);
            if (! is_string($value) || $value === '') {
                continue;
            }
            $check = Validator::make([$key => $value], [$key => array_values(array_filter(self::rules()[$key], fn ($r) => ! str_starts_with((string) $r, 'required_if') && ! str_starts_with((string) $r, 'after_or_equal')))]);
            if (! $check->fails()) {
                $out[$key] = $value;
            }
        }

        if (($out['period'] ?? null) === 'range' && (empty($out['from']) || empty($out['to']) || $out['from'] > $out['to'])) {
            unset($out['period'], $out['from'], $out['to']);
        }

        return self::clean($out);
    }

    /**
     * Quita vacíos, normaliza tipos y descarta from/to fuera de range (y date dentro de range).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string|int>
     */
    public static function clean(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out[$key] = in_array($key, ['analyst', 'department', 'limit'], true) ? (int) $value : trim((string) $value);
        }

        $out['period'] ??= self::DEFAULT_PERIOD;
        if ($out['period'] === 'range') {
            unset($out['date']);
        } else {
            unset($out['from'], $out['to']);
        }

        ksort($out);

        return $out;
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        return [
            'in' => 'El valor de :attribute no es válido.',
            'date_format' => 'La :attribute debe tener el formato AAAA-MM-DD.',
            'required_if' => 'Indica la :attribute del rango.',
            'after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
            'integer' => 'El valor de :attribute no es válido.',
            'min' => 'El valor de :attribute no es válido.',
            'max' => 'El valor de :attribute es demasiado largo.',
            'regex' => 'La cifra solicitada no existe.',
            'limit.max' => 'El tamaño de página no puede pasar de 100.',
        ];
    }

    /** @return array<string, string> */
    private static function attributes(): array
    {
        return [
            'period' => 'periodo', 'date' => 'fecha', 'from' => 'fecha inicial', 'to' => 'fecha final',
            'analyst' => 'analista', 'department' => 'departamento', 'branch' => 'sucursal', 'product' => 'producto',
            'type' => 'tipo', 'outcome' => 'resultado', 'metric' => 'cifra', 'cursor' => 'página', 'limit' => 'tamaño de página',
        ];
    }
}
