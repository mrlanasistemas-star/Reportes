<?php

namespace App\Support;

/**
 * Reglas del prorrateo de OPEX de oficina (17-dic-2026).
 *
 * - Caja de Lendus: TODO lo que es OPEX se reparte entre la plantilla de la sucursal
 *   (lo que no es OPEX — nómina, IMSS, motos, cascos, fondeo, excedentes, pólizas,
 *   pagos de crédito — ya quedó fuera antes, en OpexClassificationService).
 * - ERP: sólo lo de la oficina (renta, luz, agua, teléfono/internet, insumos, gasolina,
 *   mantenimiento, cámaras/seguridad, paquetería). Viáticos de supervisión, flyers,
 *   servicio de motos, equipo de cómputo y gastos menores se quedan en la sucursal.
 * - Partes iguales entre la plantilla activa del periodo; el centavo que sobra va a las
 *   primeras personas para que la suma cuadre exacta.
 */
class OpexProration
{
    private const ERP_PRORRATEABLE = '/GASOLINA|COMBUSTIBLE|RENTA|ARRENDAMIENTO|INSUMOS|\bLUZ\b|\bCFE\b|\bAGUA\b|TELEFON|INTERNET|MANTENIMIENTO|CAMARA|SEGURIDAD|ALARMA|ENVIOS?\b|PAQUETER|\bGUIAS?\b|\bDHL\b|LIMPIEZA|FUMIGA|BODEGA/u';

    public static function erpIsProrrateable(?string $concept): bool
    {
        $c = strtr(mb_strtoupper(trim((string) $concept)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);

        return $c !== '' && preg_match(self::ERP_PRORRATEABLE, $c) === 1;
    }

    /**
     * Reparte un monto en partes iguales, al centavo: Σ partes = monto exacto.
     *
     * @param  int[]  $ids  Personas (en el orden en que reciben el centavo sobrante).
     * @return array<int, float> id => parte
     */
    public static function split(float $amount, array $ids): array
    {
        $n = count($ids);
        if ($n === 0) {
            return [];
        }
        $cents = (int) round($amount * 100);
        $base = intdiv($cents, $n);
        $extra = $cents - $base * $n;   // puede ser negativo si el monto es negativo
        $out = [];
        foreach (array_values($ids) as $i => $id) {
            $c = $base + ($extra > 0 && $i < $extra ? 1 : 0) - ($extra < 0 && $i < -$extra ? 1 : 0);
            $out[$id] = $c / 100;
        }

        return $out;
    }
}
