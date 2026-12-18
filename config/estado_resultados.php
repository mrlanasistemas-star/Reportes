<?php

use App\Services\EstadoResultados\Classification\MovementClassifier;

return [
    /*
    | Importación de estados de cuenta: tamaño máximo del archivo en MB.
    */
    'import' => [
        'max_mb' => (int) env('ER_IMPORT_MAX_MB', 10),
        // Dimensiones máximas por hoja (se revisan ANTES de cargar el libro).
        'max_rows' => 50000,
        'max_columns' => 100,
        // Contenedor ZIP (.xlsx/.xlsm) — defensa contra bombas ZIP. Calibrado con los
        // estados de cuenta reales (11–36 partes, 0.5–6 MB descomprimidos).
        'zip' => [
            'max_entries' => 2000,
            'max_uncompressed_mb' => 150,
            'max_entry_mb' => 100,
            'max_ratio' => 100,      // razón máxima descomprimido:comprimido…
            'ratio_min_mb' => 1,     // …aplicada a partes de 1 MB o más
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Conciliación banco ↔ ERP
    |--------------------------------------------------------------------------
    | tolerancia_dias: diferencia MÁXIMA (en días naturales) entre la fecha
    | bancaria y la fecha ERP (fecha_pago, o fecha_captura si no hay pago) para
    | aceptar una conciliación. Con 0 días la coincidencia es "exacta"; dentro
    | de la tolerancia queda registrada como tipo "conciliado_erp_tolerancia"
    | (nunca se esconde). Fuera de ella el movimiento pasa a revisión.
    |
    | max_pagos_agregados: tamaño máximo de los grupos (pagos o requisiciones de
    | un mismo folio) que se prueban para las conciliaciones 1:N, N:1 y N:M (suma exacta).
    |
    | estatus_pago_parcial: estatus del ERP que DECLARAN un pago parcial. Sólo con
    | ese estatus un pago menor que la requisición se concilia como "parcial"
    | (el ERP conserva su saldo pendiente). Con cualquier otro estatus un monto
    | distinto queda en revisión ("mismo folio, monto diferente").
    */
    'conciliacion' => [
        'tolerancia_dias' => (int) env('ER_CONCILIACION_TOLERANCIA_DIAS', 3),
        'max_pagos_agregados' => 8,
        'estatus_pago_parcial' => ['PAGO_PARCIAL', 'PARCIAL', 'PAGADA_PARCIAL', 'PAGADA_PARCIALMENTE'],
    ],

    /*
    | Reversos y reembolsos.
    |  - reversos.dias: un cargo y un abono de la MISMA cuenta, mismo importe al centavo,
    |    con evidencia (mismo folio o texto de reverso/cancelación) y a ≤ N días se anulan
    |    entre sí: quedan fuera del ER con neto $0 y trazabilidad (par RV-xxx).
    |  - reembolsos.patron: texto que identifica un abono como reembolso/devolución. Si el
    |    folio lo vincula con un gasto reconocido, reduce ESA MISMA línea; si no, queda pendiente.
    */
    'reversos' => [
        'dias' => 3,
        'patron' => 'REVERS|CANCELACION|CANCELADO|DEVOLUCION SPEI|SPEI DEVUELTO|RECHAZAD',
    ],
    'reembolsos' => [
        'patron' => 'DEVOLUCION|REEMBOLSO|REINTEGRO',
    ],

    /*
    | Devoluciones de requisiciones (01-dic-2026, RequisitionRefundResolver). Reglas seguras
    | (automáticas): ERP con «Ajuste neto» negativo que cubre las devoluciones ⇒ ya neto
    | (informativa, ajuste $0); «Ajuste neto» = 0 ⇒ ERP bruto ⇒ reduce el gasto UNA vez en el
    | ER (sin tocar Radiografía). Sin desglose del ERP, ajuste distinto, varios candidatos,
    | acumulado > gasto o gasto en periodo aprobado ⇒ revisión.
    |  - otro_periodo: gasto de un periodo ANTERIOR no aprobado. 'aplicar' = se reduce en el
    |    periodo de la devolución (ajuste de periodo anterior, documentado); 'revision' = queda
    |    en revisión con sugerencia. PENDIENTE DE APROBAR por Finanzas (criterio_aprobado).
    */
    'devoluciones' => [
        'otro_periodo' => env('ER_DEVOLUCIONES_OTRO_PERIODO', 'aplicar'),
        'criterio_aprobado' => (bool) env('ER_DEVOLUCIONES_CRITERIO_APROBADO', false),
    ],

    /*
    | Procesamiento: candado por periodo para que dos procesos simultáneos no se
    | pisen (Cache::lock). lock_segundos = vida máxima del candado.
    */
    'procesamiento' => [
        'lock_segundos' => 600,
    ],

    /*
    | Aprobación: vida máxima del candado de aplicación por periodo. Antes de escribir
    | la versión se verifica que el candado siga siendo del proceso que aprueba; si
    | expiró (corrida más larga que esto) la aprobación se rechaza con 409.
    */
    'aprobacion' => [
        'lock_segundos' => 900,
    ],

    /*
    | Criterio de RECONOCIMIENTO (periodo gerencial). Versionado: se guarda en cada
    | procesamiento y en el dataset. Cambiar el criterio exige subir la versión.
    */
    'reconocimiento' => [
        'version' => '2026-11-06.1',
        'criterio' => 'flujo_bancario_con_devengo_erp',
        'reglas' => [
            'banco' => 'Un movimiento bancario se reconoce en el periodo cuyo rango contiene su FECHA BANCARIA (fecha de operación del estado de cuenta).',
            'erp' => 'Una requisición ERP se reconoce en el periodo en el que se importó el ERP (mismo universo que Radiografía), sin importar la fecha de su pago.',
            'conciliado' => 'Si un pago bancario concilia con el ERP, el gasto lo reconoce el ERP una sola vez; el banco sólo es evidencia de pago.',
            'fuera_periodo' => 'Un movimiento con fecha fuera del periodo se conserva visible como "fuera del periodo"; nunca se mueve de periodo en automático.',
            'periodo_anterior' => 'Un pago cuyo folio ERP pertenece a un periodo anterior se identifica como "ajuste de periodo anterior" y queda pendiente de revisión.',
        ],
    ],

    /*
    | Versión de las reglas de clasificación automática. Se guarda en cada
    | procesamiento para saber con qué reglas se clasificó un periodo. Sale de
    | MovementClassifier::RULES_VERSION: si un periodo no aprobado se procesó con
    | otra versión, se reprocesa solo (RulesRefreshService).
    */
    'rules_version' => MovementClassifier::RULES_VERSION,

    /*
    | Rendimiento (06-nov-2026). La base de Radiografía (lo costoso: ~3 s por periodo) se guarda
    | en caché con una FIRMA de sus insumos (InputSignature::radiography): cualquier carga,
    | reproceso, cambio de catálogo o de código produce otra firma y obliga a recalcular. La parte
    | propia del ER (movimientos, clasificaciones, ajustes) nunca se guarda: siempre es en vivo.
    | 'precalentar' encola un job que deja listas las comparativas del periodo consultado (y de
    | sus periodos de contraste) para que nadie espere el cálculo en frío en pantalla.
    */
    /*
    | Fuentes (06-nov-2026). El NOI de corporativo es una fuente PROPIA del ER (se sube en
    | ER → Fuentes). Mientras sea opcional, su falta se muestra como «Falta (recomendada)» en
    | la lista de fuentes pero NO impide aprobar; con true pasa a ser obligatoria para aprobar.
    */
    'fuentes' => [
        'noi_corporativo_obligatorio' => (bool) env('ER_NOI_CORPORATIVO_OBLIGATORIO', false),
    ],

    /*
    | Impuestos pagados (01-dic-2026) — archivo RESUMEN (Taxes/*). Criterios PENDIENTES DE APROBAR
    | por Finanzas; los valores por defecto son los conservadores:
    |  - tolerancia_cuadre: pesos de diferencia aceptados en impuesto + actualización + recargos =
    |    total pagado (el SAT redondea cada concepto a pesos). Fuera de tolerancia el archivo se rechaza.
    |  - isr_criterio: «pago» (el ISR propio se reconoce en el periodo de su FECHA DE PAGO) o
    |    «periodo_fiscal» (en el periodo del mes fiscal causado, si está sugerido o fijado).
    |  - isr_criterio_aprobado: mientras sea false el ISR propio importado NO llena la línea ISR
    |    (se muestra como candidato); la línea sigue «pendiente», nunca $0.
    |  - accesorios: actualizaciones y recargos. «informativo» (default) = se muestran aparte y no
    |    tocan el ER; «gasto_financiero» = línea propia en el resultado financiero (debajo del EBIT).
    |  - patron_banco / tolerancias: para encontrar el pago en bancos/ERP y evitar reconocerlo dos veces.
    */
    'impuestos' => [
        'tolerancia_cuadre' => env('ER_IMPUESTOS_TOLERANCIA_CUADRE', '1.00'),
        'isr_criterio' => env('ER_ISR_CRITERIO', 'pago'),
        'isr_criterio_aprobado' => (bool) env('ER_ISR_CRITERIO_APROBADO', true), // aprobado 18-dic-2026
        'accesorios' => env('ER_IMPUESTOS_ACCESORIOS', 'informativo'),
        'patron_banco' => env('ER_IMPUESTOS_PATRON_BANCO', '\b(SAT|SHCP|TESOFE|IMPUESTOS?|ISR|IVA|PAGO REFERENCIADO|CONTRIBUCIONES|RETENCION(ES)?)\b'),
        'tolerancia_dias_banco' => (int) env('ER_IMPUESTOS_TOLERANCIA_DIAS', 3),
        'tolerancia_importe_banco' => env('ER_IMPUESTOS_TOLERANCIA_IMPORTE', '1.00'),
    ],

    'cache' => [
        'base_radiografia' => (bool) env('ER_CACHE_BASE_RADIOGRAFIA', true),
        'base_ttl_minutos' => (int) env('ER_CACHE_BASE_TTL_MINUTOS', 720),
        'precalentar' => (bool) env('ER_PRECALENTAR_COMPARATIVAS', true),
        'precalentar_cola' => env('ER_PRECALENTAR_COLA', 'default'),
    ],

    /*
    | Gastos financieros (20-nov-2026): intereses de créditos (LEROM, BBVA) desde su tabla de
    | amortización. Sólo el INTERÉS va entre EBIT y EBT; el capital no entra al ER.
    |  - tolerancia_cuadre: diferencia máxima (pesos) para aceptar interés + capital (+ IVA) = pago;
    |    si no cuadra se avisa, no se rechaza.
    |  - tolerancia_dias_banco / tolerancia_importe_banco: para vincular cada pago esperado de la
    |    tabla con el cargo «CREDITO LEROM/BBVA» del estado de cuenta (sólo evidencia).
    */
    'gastos_financieros' => [
        'tolerancia_cuadre' => env('ER_AMORTIZACION_TOLERANCIA_CUADRE', '0.05'),
        'tolerancia_dias_banco' => (int) env('ER_AMORTIZACION_TOLERANCIA_DIAS', 3),
        'tolerancia_importe_banco' => env('ER_AMORTIZACION_TOLERANCIA_IMPORTE', '1.00'),
        // Ventana (días) para marcar un pago como atrasado / adelantado fuera de la tolerancia.
        'ventana_dias_atraso' => (int) env('ER_AMORTIZACION_VENTANA_ATRASO', 10),
        // RESPALDO (01-dic-2026): sólo aplica a créditos SIN política propia. La comisión de cada
        // crédito la decide su política (estado_resultados_credits.commission_policy, ver
        // CreditRecognitionPolicy): LEROM = devengo por calendario, PENDIENTE DE APROBAR.
        'comisiones_en_resultado_financiero' => (bool) env('ER_COMISIONES_EN_RESULTADO_FINANCIERO', false),
        // Diferencia máxima (pesos) entre los totales del documento (renglón TOTAL, «Total pagado por
        // nosotros») y la suma de los renglones; fuera de ella la tabla se rechaza completa.
        'tolerancia_totales' => env('ER_AMORTIZACION_TOLERANCIA_TOTALES', '1.00'),
        // Máximo de cuotas consecutivas que un solo cargo al acreedor puede pagar (LEROM semanal = 5).
        'max_cuotas_por_cargo' => (int) env('ER_AMORTIZACION_MAX_CUOTAS_POR_CARGO', 10),
        // Prorrateo gerencial del costo financiero por sucursal (analítico, no toca el ER).
        'prorrateo' => [
            'metodo' => env('ER_PRORRATEO_GASTOS_FINANCIEROS', 'aportaciones'),
        ],
    ],
];
