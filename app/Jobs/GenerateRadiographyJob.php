<?php

namespace App\Jobs;

use App\Mail\ReportGeneratedMail;
use App\Mail\ReportGenerationFailedMail;
use App\Models\Period;
use App\Models\PeriodIncident;
use App\Models\PeriodRadiographyExport;
use App\Models\PeriodRadiographyRun;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Services\AttributionRequirementService;
use App\Services\EmployeeBranchAutoMatchService;
use App\Services\ExpenseObservationAttributionService;
use App\Services\ExpenseReview\ExpenseReviewService;
use App\Services\FinanciamientoMotosAssignmentService;
use App\Services\Expenses\LendusCajaTwinService;
use App\Services\GastosExcelBranchResolverService;
use App\Services\Notifications\ReporteriaNotificationService;
use App\Services\Pdf\PdfRenderException;
use App\Services\PeriodConsolidationService;
use App\Services\PeriodDerivedDataCleaner;
use App\Services\PeriodRadiographyService;
use App\Services\RadiografiaExportService;
use App\Services\Radiography\RadiographySnapshotBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Job en cola que genera la Radiografía financiera de un periodo (Excel + PDF).
 *
 * Lo despachan MonthlyReportController, ReportUploadController, DashboardController
 * y el comando GenerarRadiografiaCommand. Se ejecuta por identidad de reporte
 * (periodo + tipo simple/comparativo + alcance general/sucursal/gestor), de modo
 * que un reporte simple y uno comparativo del mismo periodo coexisten.
 *
 * Flujo (el avance se guarda en period_radiography_runs.metadata):
 *  1. Calcula el resumen del periodo (PeriodRadiographyService::generate).
 *  2. Auto-asigna sucursal a empleados que aún no la tienen.
 *  3. Resuelve sucursal de gastos Excel de Lendus y Financiamiento de Motos (no bloqueante),
 *     atribuye OPEX a colaboradores por Observación/Justificación (no bloqueante) y
 *     aplica la revisión manual de gastos.
 *  4. Consolida el resumen por empleado (fact_period_employee_summary).
 *  5-6. Exporta Excel y PDF.
 *  7. Registra las exportaciones, marca success y SOLO ENTONCES borra la versión
 *     anterior de la misma identidad (un intento fallido nunca destruye el último éxito).
 * Después precalienta la caché del dashboard, notifica y registra tiempos por etapa.
 *
 * Cancelación: todas las transiciones de estado son compare-and-set; si el usuario
 * cancela, el run queda `cancelled` sin correo de error.
 */
class GenerateRadiographyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1800;

    public int $tries = 3;

    public int $maxExceptions = 1;

    /**
     * @param  int  $periodId  Periodo a generar.
     * @param  int|null  $userId  Usuario que lo solicitó (correo y notificación).
     * @param  int|null  $runId  Run ya creado por el controlador; si es null se crea uno nuevo.
     * @param  array  $config  Configuración del reporte: report_type, scope, compare_period_id, branch_id, employee_id, etc.
     */
    public function __construct(
        public int $periodId,
        public ?int $userId = null,
        public ?int $runId = null,
        public array $config = [],
    ) {}

    /**
     * Evita ejecución duplicada del mismo periodo si el driver de cola libera el
     * job antes de que termine (retry_after mal configurado, worker duplicado,
     * etc.) — sin este guard, dos ejecuciones concurrentes pueden pisarse los
     * archivos/registros generados y dejar un status="failed" falso aunque la
     * otra ejecución sí haya terminado bien. El candado expira a los 30 min.
     *
     * @return array<int,object> Middleware WithoutOverlapping por periodo.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('generate-radiography-period-'.$this->periodId))->expireAfter(1800)];
    }

    /**
     * Ejecuta el flujo completo descrito en la clase.
     * Efectos: escribe period_summaries, employee_branch_assignments, asignaciones de
     * gastos, fact_period_employee_summary, period_radiography_runs/exports e
     * incidencias; genera archivos Excel/PDF; borra la versión anterior de la
     * identidad; despacha WarmDashboardTrendCacheJob; envía notificación y correo.
     *
     * Lanza ModelNotFoundException (findOrFail) si el periodo no existe.
     *
     * @param  PeriodRadiographyService  $radiographyService  Calcula el resumen del periodo.
     * @param  RadiografiaExportService  $exportService  Genera Excel y PDF.
     * @param  PeriodConsolidationService  $consolidationService  Consolida el resumen por empleado.
     * @param  PeriodDerivedDataCleaner  $cleaner  Borra reportes previos de la misma identidad.
     * @param  EmployeeBranchAutoMatchService  $branchAutoMatch  Auto-asignación empleado → sucursal.
     * @param  FinanciamientoMotosAssignmentService  $motosAssignment  Vincula Financiamiento de Motos con empleado/sucursal.
     * @param  GastosExcelBranchResolverService  $gastosExcelResolver  Empareja gastos Excel de Lendus contra el PDF.
     * @param  RadiographySnapshotBuilder  $snapshotBuilder  Se usa para resolver los periodos de datos (semanas base).
     * @param  ExpenseObservationAttributionService  $expenseAttribution  Atribuye OPEX a colaboradores.
     * @param  AttributionRequirementService  $attributionRequirement  Decide si la atribución es obligatoria.
     *
     * @throws \Throwable Relanza fallos reales de generación (tras marcar el run como failed y avisar).
     */
    public function handle(
        PeriodRadiographyService $radiographyService,
        RadiografiaExportService $exportService,
        PeriodConsolidationService $consolidationService,
        PeriodDerivedDataCleaner $cleaner,
        EmployeeBranchAutoMatchService $branchAutoMatch,
        FinanciamientoMotosAssignmentService $motosAssignment,
        GastosExcelBranchResolverService $gastosExcelResolver,
        RadiographySnapshotBuilder $snapshotBuilder,
        ExpenseObservationAttributionService $expenseAttribution,
        AttributionRequirementService $attributionRequirement,
    ): void {
        @ini_set('memory_limit', '1024M');
        @ini_set('max_execution_time', '1800');
        @set_time_limit(1800);

        // ── Observabilidad de duración (Problema 6) — SOLO mide tiempos, no toca
        // ninguna fórmula/cálculo financiero. Permite saber qué etapa es lenta
        // (snapshot/consolidación vs Excel vs PDF vs correo) sin adivinar.
        $tStart = microtime(true);

        // Regeneración rápida (23-nov-2026): llega desde «Actualizar reporte con
        // clasificaciones». Los registros del periodo no cambiaron (solo asignaciones de
        // la revisión de gastos, ya aplicadas al guardar), así que se omiten los pasos 3,
        // 3b y 3c, que darían el mismo resultado. Se quita del config para que el cálculo
        // y las exportaciones reciban exactamente la configuración de siempre.
        $fastReclassification = (bool) ($this->config['regeneracion_rapida'] ?? false);
        unset($this->config['regeneracion_rapida']);

        $period = Period::query()->findOrFail($this->periodId);

        $run = $this->runId
            ? PeriodRadiographyRun::query()->find($this->runId)
            : null;

        // ── Identidad del reporte (simple vs comparativo vs por sucursal/gestor) ──
        // Un reporte simple y un comparativo del mismo periodo NO son el mismo
        // reporte: deben poder coexistir. La identidad se calcula una sola vez aquí
        // y se persiste en el run/exports para que limpieza, listado y descarga
        // resuelvan siempre por identidad, nunca solo por period_id.
        $reportType = $this->config['report_type'] ?? 'simple';
        $scope = $this->config['scope'] ?? 'general';
        $identity = [
            'period_id' => $period->id,
            'report_type' => $reportType,
            'scope' => $scope,
            'comparison_period_id' => ! empty($this->config['compare_period_id']) ? (int) $this->config['compare_period_id'] : null,
            'branch_id' => ! empty($this->config['branch_id']) ? (int) $this->config['branch_id'] : null,
            'employee_id' => ! empty($this->config['employee_id']) ? (int) $this->config['employee_id'] : null,
        ];
        $isComparativeOrScoped = $reportType !== 'simple' || $scope !== 'general';

        if (! $run) {
            $run = PeriodRadiographyRun::query()->create(array_merge($identity, [
                'status' => 'queued',
                'queued_at' => now(),
                'created_by' => $this->userId,
                'log' => 'Radiografía en cola.',
                'metadata' => $this->config ? ['config' => $this->config] : null,
            ]));
        }

        // Marca como running y registra la hora de inicio — también (re)persiste la identidad por si
        // este run se creó antes (en el controlador) sin estas columnas.
        // Fase 10 — transición ATÓMICA a running (compare-and-set): un run que el
        // usuario canceló mientras estaba en cola NUNCA se "resucita" (antes este
        // update lo pasaba a running y terminaba como success). Reintentos de un run
        // fallido siguen funcionando igual que antes.
        $claimed = PeriodRadiographyRun::query()->whereKey($run->id)->where('status', '!=', 'cancelled')->update(array_merge($identity, [
            'status' => 'running',
            'started_at' => $run->started_at ?: now(),
            'finished_at' => null,
        ]));
        if ($claimed === 0) {
            Log::info('GenerateRadiographyJob: el run fue cancelado antes de iniciar; no se genera nada.', ['run_id' => $run->id, 'period_id' => $period->id]);

            return;
        }
        $run->refresh();
        $this->updateProgress($run, 3, 'Iniciando generación', 'Preparando configuración del reporte.');

        try {
            // ── 1. Genera el resumen (métricas de Gastos/Recuperación/Colocación/Cartera) ──
            // NO se borra la versión anterior de ESTA MISMA identidad aquí (antes sí se
            // hacía, al principio, antes de intentar nada). PROBLEMA 2/4/5 (auditoría
            // 27-ago-2026): borrar de entrada dejaba el reporte SIN NINGÚN success si esta
            // nueva regeneración fallaba en un paso posterior (Excel/PDF/asignaciones) —
            // el intento anterior, exitoso, ya no existía ni en BD ni en disco, así que
            // Vista previa/Exportación (que dependen del último ÉXITO de la identidad, ver
            // PeriodRadiographyRun::resolveForIdentity()) quedaban bloqueadas pese a que el
            // histórico (MonthlyReportController) mostraba "Generado" un instante antes.
            // Ahora la limpieza ocurre DESPUÉS de confirmar que el Excel/PDF nuevos existen
            // (ver bloque 7 más abajo) — un intento fallido nunca destruye el último éxito.
            // ── 0. Caja Lendus: une cada gasto del Excel con su gemelo del PDF ANTES de
            // calcular — el OPEX usa la sucursal del PDF y la clasificación del Excel
            // (17-dic-2026). No bloqueante: sin vínculos el reporte sigue con el PDF solo.
            try {
                app(LendusCajaTwinService::class)->pairForPeriods($snapshotBuilder->resolveDataIdsPublic($period));
            } catch (\Throwable $e) {
                Log::warning('GenerateRadiographyJob: LendusCajaTwinService falló (no bloqueante).', ['period_id' => $period->id, 'message' => $e->getMessage()]);
            }

            $this->updateProgress($run, 12, 'Calculando métricas financieras', 'Analizando cobranza, colocación, nómina y cartera del periodo. Esta etapa puede tardar varios minutos.');
            $summary = $radiographyService->generate($period, $this->userId, $this->config);

            $this->updateProgress($run, 48, 'Métricas calculadas', 'Resumen del periodo registrado. Iniciando revisión de asignaciones.');
            $run->update(['period_summary_id' => $summary->id]);

            $dataIds = $snapshotBuilder->resolveDataIdsPublic($period);

            if ($fastReclassification) {
                $this->updateProgress($run, 67, 'Actualización rápida', 'Solo cambiaron clasificaciones de gastos: se omiten la revisión de asignaciones y las atribuciones automáticas (los registros no cambiaron).');
            } else {
                // ── 3. Verifica y refina asignaciones de sucursal (lee tablas fact, NO re-importa) ──
                // Se omite si todo empleado relevante ya tiene asignación (EBA) — evita un escaneo de 168×61K filas.
                $this->updateProgress($run, 55, 'Revisando asignaciones de sucursales', 'Verificando y refinando asignaciones automáticas de empleados por cobranza, colocación y cartera.');
                if ($this->shouldRunAutomatch($period->id)) {
                    $branchAutoMatch->handle($period->id, function (int $percent, string $step, string $log) use ($run) {
                        $this->updateProgress($run, $percent, $step, $log);
                    });
                } else {
                    $this->updateProgress($run, 66, 'Asignaciones verificadas', 'Todos los empleados ya tienen sucursal — omitiendo auto-asignación.');
                }

                // ── 3b. Resuelve gastos Excel de Lendus / Financiamiento de Motos-Cascos →
                // employee_id/branch_id ──────────────────────────────────────────────────
                // Retoma 21-sep-2026, Parte A: ANTES estos dos pasos lanzaban RuntimeException
                // y detenían TODA la generación (incluso un comparativo GENERAL) si un solo
                // gasto del Excel no tenía contraparte exacta (monto+fecha) en el PDF de
                // Lendus. Bug de regla de negocio, no de datos: OPEX y "Nómina y Capital
                // Humano" — general Y por sucursal — se calculan SIEMPRE desde el PDF de
                // Lendus (100% resuelto en su propia columna Sucursal), nunca desde este
                // Excel — ver AttributionRequirementService. Un gasto sin par en el PDF
                // SIGUE contando íntegro en OPEX/Nómina; solo queda pendiente el desglose
                // informativo por sucursal/gestor derivado del Excel. Ya NO bloqueante para
                // ningún scope — se registra como incidencia informativa (PeriodIncident) +
                // metadata del run, nunca "generación detenida".
                $this->updateProgress($run, 66, 'Resolviendo sucursal de gastos Excel', 'Emparejando cada gasto del Excel de Lendus contra su fila equivalente en el PDF (monto + fecha) para enriquecer el desglose por sucursal.');
                $this->resolveGastosExcelNonBlocking($gastosExcelResolver, $attributionRequirement, $period, $summary, $dataIds, $reportType, $scope, $run);

                $this->updateProgress($run, 67, 'Resolviendo Financiamiento de Motos', 'Vinculando cada movimiento de Financiamiento de Motos/Cascos con su empleado y sucursal.');
                $this->resolveMotosNonBlocking($motosAssignment, $attributionRequirement, $period, $summary, $dataIds, $reportType, $scope, $run);

                // ── 3c. Atribuir OPEX a colaboradores vía Observación/Justificación ────────
                // NO bloqueante — igual que los pasos anteriores (gastosExcelResolver/
                // motosAssignment, que desde el 21-sep-2026 tampoco detienen la generación),
                // aquí "no atribuible"/"ambiguo"/"conflicto" son estados finales VÁLIDOS y
                // esperados (el gasto sigue siendo OPEX general/sucursal igual que antes, solo
                // no se pudo vincular a un colaborador específico) — nunca deben detener la
                // generación del reporte. Cualquier excepción inesperada se loggea y se
                // ignora: es una mejora dimensional, no un requisito para que el reporte exista.
                $this->updateProgress($run, 67, 'Atribuyendo gastos a colaboradores', 'Resolviendo el colaborador beneficiario de gastos OPEX vía Observación/Justificación del reporte de gastos.');
                try {
                    $expenseAttribution->attributeForPeriod($period, $dataIds);
                } catch (\Throwable $attributionException) {
                    Log::warning('GenerateRadiographyJob: no se pudo atribuir OPEX a colaboradores vía Observación/Justificación (el reporte sigue generándose con los gastos sin esa atribución adicional).', [
                        'period_id' => $period->id,
                        'run_id' => $run->id,
                        'exception' => get_class($attributionException),
                        'message' => $attributionException->getMessage(),
                    ]);
                }
            }

            // ── 3d. Revisión manual de gastos (opcional) — las decisiones del usuario ganan
            // sobre la atribución automática de 3b/3c. Sin decisiones: no escribe nada.
            foreach (array_unique(array_map('intval', $dataIds)) as $reviewPeriodId) {
                app(ExpenseReviewService::class)->applyForPeriodSafely($reviewPeriodId);
            }

            // ── 4. Consolida resúmenes por empleado (llena fact_period_employee_summary) ──
            $this->updateProgress($run, 68, 'Consolidando resumen de empleados', 'Calculando totales de nómina, percepciones y deducciones por persona y sucursal.');
            $consolidationService->consolidate($period);

            // Fin de la etapa de cálculo/consolidación ("snapshot" en el sentido de
            // observabilidad — datos ya listos para exportar).
            $tSnapshotReady = microtime(true);

            // ── 5. Exporta Excel (desde cero, sin plantilla) ──
            // Comparativo/por sucursal/por gestor usan el builder con config (que SÍ
            // arma un archivo distinto), nunca el simple — este era el bug raíz por
            // el que un comparativo terminaba descargando el reporte simple.
            $this->updateProgress($run, 75, 'Generando Excel', 'Construyendo hojas, tablas y formato del reporte.');
            $tExcelStart = microtime(true);
            $path = $isComparativeOrScoped
                ? $exportService->exportWithConfig($period, $this->config)
                : $exportService->export($period, $this->config);
            $tExcelEnd = microtime(true);

            // ── 6. Exporta PDF (Blade + Browsershot/Puppeteer/Chrome) ──
            $this->updateProgress($run, 90, 'Generando PDF', 'Renderizando el reporte en formato PDF.');
            $tPdfStart = microtime(true);
            $pdfPath = $isComparativeOrScoped
                ? $exportService->exportPdfWithConfig($period, $this->config)
                : $exportService->exportPdf($period, $this->config);
            $tPdfEnd = microtime(true);
        } catch (RadiographyGenerationCancelled) {
            Log::info('GenerateRadiographyJob: generación cancelada por el usuario durante el proceso.', ['run_id' => $run->id, 'period_id' => $period->id]);

            return;
        } catch (\Throwable $exception) {
            // Fallo REAL: no se generaron archivos válidos. Marca el run como
            // fallido y notifica por correo — este es el único caso que debe
            // producir un correo de error.
            Log::error('GenerateRadiographyJob falló.', [
                'period_id' => $period->id,
                'run_id' => $run->id,
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ]);

            $publicError = $this->publicErrorMessage($exception);
            $errorCode = $this->publicErrorCode($exception);

            // PROBLEMA 7: metadata equivalente a error_code/error_message — el mensaje
            // genérico ya no es lo único disponible para la UI; error_code permite
            // mostrar/clasificar el fallo sin adivinar a partir de texto libre.
            $errMeta = array_merge(is_array($run->metadata) ? $run->metadata : [], [
                'current_step' => 'Error',
                'error_code' => $errorCode,
            ]);

            // Fase 10 — compare-and-set: si el usuario canceló mientras tanto, el run
            // se queda cancelado (sin correo de error ni reintento).
            $markedFailed = PeriodRadiographyRun::query()->whereKey($run->id)->where('status', 'running')->update([
                'status' => 'failed',
                'finished_at' => now(),
                'log' => $publicError,
                'error_message' => $publicError,
                'metadata' => json_encode($errMeta),
            ]);
            if ($markedFailed === 0) {
                Log::info('GenerateRadiographyJob: el run fue cancelado; se omite la marca de error.', ['run_id' => $run->id]);

                return;
            }
            $run->refresh();

            $this->notifyUser(
                subject: 'Error al generar Radiografía',
                message: $publicError,
                period: $period,
                run: $run,
                success: false,
            );

            throw $exception;
        }

        // ── 7. Registro de exportaciones y correo de éxito ──────────────────────
        // A partir de aquí, el Excel y el PDF YA EXISTEN en disco y son válidos. Un
        // fallo en este bloque (p. ej. un hipo de BD al guardar el registro) NO
        // significa que el reporte no se generó — nunca debe mandar un correo de
        // error ni marcar el run como failed; a lo más, deja constancia en el log.
        try {
            $this->updateProgress($run, 97, 'Registrando exportaciones', 'Guardando rutas de descarga en base de datos.');

            $summary = PeriodSummary::query()
                ->where('period_id', $period->id)
                ->first();

            if ($summary) {
                PeriodRadiographyExport::query()->create([
                    'period_summary_id' => $summary->id,
                    'run_id' => $run->id,
                    'export_path' => $path,
                    'file_type' => 'excel',
                    'template_version' => config('app.version'),
                    'metadata' => ['period_id' => $period->id, 'period_label' => $period->label, 'config' => $this->config],
                    'exported_at' => now(),
                    'exported_by' => $this->userId,
                ]);

                PeriodRadiographyExport::query()->create([
                    'period_summary_id' => $summary->id,
                    'run_id' => $run->id,
                    'export_path' => $pdfPath,
                    'file_type' => 'pdf',
                    'template_version' => config('app.version'),
                    'metadata' => ['period_id' => $period->id, 'period_label' => $period->label, 'config' => $this->config],
                    'exported_at' => now(),
                    'exported_by' => $this->userId,
                ]);
            }

            $finalMeta = array_merge(is_array($run->metadata) ? $run->metadata : [], [
                'progress_percent' => 100,
                'current_step' => 'Completado',
            ]);

            // Fase 10 — compare-and-set: success SOLO si el run sigue en running en el
            // mismo UPDATE. Si el usuario canceló durante el Excel/PDF, se queda
            // cancelado y NO se borra la versión exitosa anterior de esta identidad.
            $markedSuccess = PeriodRadiographyRun::query()->whereKey($run->id)->where('status', 'running')->update([
                'status' => 'success',
                'period_summary_id' => $summary?->id,
                'finished_at' => now(),
                'log' => 'Radiografía generada. Excel y PDF listos para descargar.',
                'metadata' => json_encode($finalMeta),
                'output_excel_path' => $path,
                'output_pdf_path' => $pdfPath,
            ]);
            if ($markedSuccess === 0) {
                throw new RadiographyGenerationCancelled('Cancelada al terminar.');
            }
            $run->refresh();

            $this->cleanupPreviousIdentityVersion($cleaner, $period, $identity, $run->id);
        } catch (RadiographyGenerationCancelled) {
            // Las exportaciones registradas de ESTE run cancelado no deben quedar como descargables.
            PeriodRadiographyExport::query()->where('run_id', $run->id)->delete();
            Log::info('GenerateRadiographyJob: cancelada mientras se registraban las exportaciones; el run queda cancelado.', ['run_id' => $run->id]);

            return;
        } catch (\Throwable $bookkeepingException) {
            Log::error('GenerateRadiographyJob: el Excel/PDF se generaron correctamente pero falló el registro posterior (esto NO debe disparar un correo de error).', [
                'period_id' => $period->id,
                'run_id' => $run->id,
                'exception' => get_class($bookkeepingException),
                'message' => $bookkeepingException->getMessage(),
            ]);

            // Los archivos son reales — el run se marca success igual, aunque el
            // registro de exportaciones haya fallado parcialmente.
            $markedSuccess = PeriodRadiographyRun::query()->whereKey($run->id)->where('status', 'running')->update([
                'status' => 'success',
                'finished_at' => now(),
                'log' => 'Radiografía generada. Excel y PDF listos para descargar.',
                'output_excel_path' => $path,
                'output_pdf_path' => $pdfPath,
            ]);
            if ($markedSuccess === 0) {
                PeriodRadiographyExport::query()->where('run_id', $run->id)->delete();

                return;
            }
            $run->refresh();

            $this->cleanupPreviousIdentityVersion($cleaner, $period, $identity, $run->id);
        }

        // El periodo recién generado puede cambiar la tendencia EBITDA/OPEX del
        // dashboard (nueva key de caché) — recalentarla aquí evita que el primer
        // usuario que abra el dashboard pague ese costo en su propia request.
        WarmDashboardTrendCacheJob::dispatch($period->id);

        // Lo mismo para el Análisis de Pareto: la nueva radiografía cambia su key
        // de caché, así que se precalienta aquí para que el primer usuario no
        // espere la reconstrucción por sucursal y por colaborador.
        WarmParetoCacheJob::dispatch($period->id);

        $tMailStart = microtime(true);
        $this->notifyUser(
            subject: 'Radiografía lista',
            message: "La Radiografía del periodo {$period->label} ya está lista. Puedes consultarla en Reportes mensuales.",
            period: $period,
            success: true,
            run: $run,
        );
        $tMailEnd = microtime(true);

        $this->logPerformance($run, $identity, [
            'snapshot' => $tSnapshotReady - $tStart,
            'excel' => $tExcelEnd - $tExcelStart,
            'pdf' => $tPdfEnd - $tPdfStart,
            'mail' => $tMailEnd - $tMailStart,
            'total' => $tMailEnd - $tStart,
        ]);
    }

    /**
     * Observabilidad de duración (Problema 6): deja constancia de cuánto tardó cada
     * etapa — snapshot/consolidación, Excel, PDF, correo y total — tanto en el log
     * (una línea fácil de grep: "Radiography generation performance") como en
     * run.metadata['timings'], para poder comparar entre corridas sin adivinar cuál
     * etapa es el cuello de botella. No participa en ningún cálculo del reporte.
     *
     * @param  PeriodRadiographyRun  $run  Run terminado.
     * @param  array  $identity  Identidad del reporte (periodo, tipo, alcance...).
     * @param  array  $seconds  Segundos por etapa: snapshot, excel, pdf, mail, total.
     */
    private function logPerformance(PeriodRadiographyRun $run, array $identity, array $seconds): void
    {
        $rounded = array_map(fn ($s) => round($s, 1), $seconds);

        Log::info('Radiography generation performance', array_merge($identity, [
            'run_id' => $run->id,
            'snapshot_sec' => $rounded['snapshot'],
            'excel_sec' => $rounded['excel'],
            'pdf_sec' => $rounded['pdf'],
            'mail_sec' => $rounded['mail'],
            'total_sec' => $rounded['total'],
            'summary' => sprintf(
                'snapshot: %.1f sec | excel: %.1f sec | pdf: %.1f sec | mail: %.1f sec | total: %.1f sec',
                $rounded['snapshot'], $rounded['excel'], $rounded['pdf'], $rounded['mail'], $rounded['total']
            ),
        ]));

        $run->update([
            'metadata' => array_merge(is_array($run->metadata) ? $run->metadata : [], [
                'timings' => $rounded,
            ]),
        ]);
    }

    /**
     * Actualiza el avance del run en BD y mantiene sincronizado el modelo en memoria.
     * Combina con la metadata existente para conservar campos previos (p. ej. config).
     * Es además el punto de cancelación cooperativa: solo escribe si el run sigue en
     * `running`.
     *
     * @param  PeriodRadiographyRun  $run  Run en curso.
     * @param  int  $percent  Porcentaje de avance (0-100).
     * @param  string  $step  Nombre corto de la etapa actual.
     * @param  string  $log  Mensaje descriptivo para la pantalla de progreso.
     *
     * @throws RadiographyGenerationCancelled Si el usuario canceló la generación.
     */
    private function updateProgress(PeriodRadiographyRun $run, int $percent, string $step, string $log): void
    {
        $newMeta = array_merge(
            is_array($run->metadata) ? $run->metadata : [],
            ['progress_percent' => $percent, 'current_step' => $step]
        );
        if ($this->config) {
            $newMeta['config'] = $this->config;
        }
        // Fase 10 — punto de cancelación cooperativa: el progreso solo se escribe si
        // el run SIGUE en running (compare-and-set); si el usuario lo canceló, se
        // detiene aquí sin pisar su estado.
        $updated = PeriodRadiographyRun::query()->whereKey($run->id)->where('status', 'running')
            ->update(['log' => $log, 'metadata' => json_encode($newMeta)]);
        if ($updated === 0 && PeriodRadiographyRun::query()->whereKey($run->id)->value('status') === 'cancelled') {
            throw new RadiographyGenerationCancelled('Generación cancelada por el usuario.');
        }
        // mantiene sincronizado el atributo en memoria para la siguiente combinación
        $run->setAttribute('log', $log);
        $run->setAttribute('metadata', $newMeta);
        $run->syncOriginalAttributes(['log', 'metadata']);
    }

    /**
     * Envía la notificación de campana/push y, si el usuario tiene correo y su
     * preferencia de "reporte" lo permite, el correo de éxito (ReportGeneratedMail)
     * o de error (ReportGenerationFailedMail). El enlace apunta al reporte realmente
     * generado (vista del run para comparativos/por alcance; vista previa para el
     * simple general). Nunca lanza: errores de correo solo se registran.
     *
     * @param  string  $subject  Asunto descriptivo (se usa solo como referencia).
     * @param  string  $message  Mensaje para el correo de error.
     * @param  Period  $period  Periodo generado.
     * @param  bool  $success  true si la generación fue exitosa.
     * @param  PeriodRadiographyRun|null  $run  Run del reporte; si es null se busca.
     */
    private function notifyUser(string $subject, string $message, Period $period, bool $success, ?PeriodRadiographyRun $run = null): void
    {
        if (! $this->userId) {
            return;
        }

        $user = User::query()->find($this->userId);

        if (! $user) {
            return;
        }

        $run ??= $this->runId
            ? PeriodRadiographyRun::query()->find($this->runId)
            : PeriodRadiographyRun::query()->where('period_id', $period->id)->latest('id')->first();

        try {
            // El CTA del correo debe apuntar al reporte REALMENTE generado — un
            // comparativo/por sucursal/por gestor nunca debe mandar al preview plano
            // del reporte simple del periodo (mismo criterio que
            // ReportUploadController::generationProgress()).
            $isSimpleGeneral = ($run?->report_type ?: 'simple') === 'simple' && ($run?->scope ?: 'general') === 'general';
            $downloadUrl = ($run && ! $isSimpleGeneral)
                ? route('reportes-mensuales.run-ver', $run->id)
                : route('reportes-mensuales.preview', $period->id);

            // 23-nov-2026 — campana + Web Push (en cola; el servicio nunca lanza excepción).
            $notifications = app(ReporteriaNotificationService::class);
            $notifications->radiographyFinished($this->userId, $period, $run, $success, $success ? $downloadUrl : null);

            if (! $user->email || ! $notifications->wantsMail($user, UserNotificationPreference::TYPE_REPORTE)) {
                return;
            }

            if (! $success) {
                Mail::to($user->email)->send(
                    new ReportGenerationFailedMail($period, $user, $run, $message)
                );
            } else {
                Mail::to($user->email)->send(
                    new ReportGeneratedMail($period, $user, $run, $downloadUrl)
                );
            }
        } catch (\Throwable $exception) {
            Log::warning('No se pudo enviar correo de Radiografía.', [
                'user_id' => $this->userId,
                'period_id' => $period->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Borra el/los run(s)/export(s)/archivo(s) previos de la MISMA identidad, ahora
     * que el Excel/PDF nuevos ya están confirmados en disco y registrados (ver
     * comentario en el bloque try principal — PROBLEMA 2/4/5). Un fallo aquí es solo
     * housekeeping (deja un archivo viejo huérfano en disco) — nunca debe convertir
     * una generación ya exitosa en un run failed ni disparar un correo de error.
     *
     * @param  PeriodDerivedDataCleaner  $cleaner  Servicio de limpieza.
     * @param  Period  $period  Periodo del reporte.
     * @param  array  $identity  Identidad del reporte.
     * @param  int  $currentRunId  Run recién generado (se excluye de la limpieza).
     */
    private function cleanupPreviousIdentityVersion(PeriodDerivedDataCleaner $cleaner, Period $period, array $identity, int $currentRunId): void
    {
        try {
            $cleaner->clearGeneratedReportsForIdentity($period, $identity, excludeRunId: $currentRunId);
        } catch (\Throwable $cleanupException) {
            Log::warning('GenerateRadiographyJob: no se pudo limpiar la versión anterior de esta identidad (el reporte nuevo generado sigue siendo válido).', [
                'period_id' => $period->id,
                'run_id' => $currentRunId,
                'identity' => $identity,
                'exception' => get_class($cleanupException),
                'message' => $cleanupException->getMessage(),
            ]);
        }
    }

    /**
     * PROBLEMA 7: código corto y estable para que la UI clasifique el fallo sin
     * adivinar a partir de texto libre (el stack trace completo solo va al log).
     * Se deduce de la clase de la excepción o de fragmentos conocidos del mensaje.
     *
     * @param  \Throwable  $exception  Error de generación.
     * @return string Código GENERATION_* o el código propio de PdfRenderException.
     */
    private function publicErrorCode(\Throwable $exception): string
    {
        if ($exception instanceof PdfRenderException) {
            return $exception->code();
        }

        $msg = $exception->getMessage();

        if (
            str_contains($msg, 'PhpOffice') || str_contains($msg, 'PhpSpreadsheet') ||
            str_contains($msg, 'Spreadsheet') || str_contains(get_class($exception), 'PhpOffice')
        ) {
            return 'GENERATION_EXCEL_FAILED';
        }

        if (str_contains($msg, 'SQLSTATE') || str_contains($msg, 'QueryException') || str_contains(get_class($exception), 'QueryException')) {
            return 'GENERATION_QUERY_FAILED';
        }

        if (str_contains($msg, 'Faltan fuentes') || str_contains($msg, 'No se puede generar la Radiografía')) {
            return 'GENERATION_MISSING_SOURCES';
        }

        if (str_contains($msg, 'no quedó procesada') || str_contains($msg, 'no tiene ruta de almacenamiento')) {
            return 'GENERATION_SOURCE_NOT_PROCESSED';
        }

        if (str_contains($msg, 'No se pudo emparejar contra el PDF de Lendus')) {
            return 'GENERATION_EXPENSE_BRANCH_UNRESOLVED';
        }

        if (str_contains($msg, 'No se pudo determinar empleado/sucursal para')) {
            return 'GENERATION_MOTOS_UNRESOLVED';
        }

        return 'GENERATION_UNKNOWN_FAILED';
    }

    /**
     * Traduce el error técnico a un mensaje en español apto para el usuario: Excel,
     * consulta SQL, o un genérico. Los mensajes de negocio deliberados (faltan
     * fuentes, fuente no procesada, gastos/motos sin resolver) se muestran tal cual.
     *
     * @param  \Throwable  $exception  Error de generación.
     * @return string Mensaje visible en pantalla y correo.
     */
    private function publicErrorMessage(\Throwable $exception): string
    {
        if ($exception instanceof PdfRenderException) {
            return $exception->getMessage();
        }

        $msg = $exception->getMessage();

        if (
            str_contains($msg, 'PhpOffice') ||
            str_contains($msg, 'PhpSpreadsheet') ||
            str_contains($msg, 'Call to undefined method') ||
            str_contains($msg, 'Spreadsheet') ||
            str_contains(get_class($exception), 'PhpOffice')
        ) {
            return 'No se pudo preparar el archivo Excel del reporte. Revisa la configuración del formato e inténtalo nuevamente.';
        }

        if (
            str_contains($msg, 'SQLSTATE') ||
            str_contains($msg, 'QueryException') ||
            str_contains(get_class($exception), 'QueryException')
        ) {
            return 'No se pudo consultar la información del reporte. Verifica que los datos del periodo estén procesados correctamente.';
        }

        if (
            str_contains($msg, 'Faltan fuentes') ||
            str_contains($msg, 'No se puede generar la Radiografía')
        ) {
            return $msg;
        }

        if (str_contains($msg, 'no quedó procesada') || str_contains($msg, 'no tiene ruta de almacenamiento')) {
            return $msg;
        }

        // Estas dos son detenciones de negocio DELIBERADAS (GastosExcelBranchResolverService::
        // resolveForPeriodOrFail() / FinanciamientoMotosAssignmentService::assignForPeriodOrFail())
        // — su mensaje ya explica exactamente qué registro falta emparejar y qué hacer al
        // respecto. Antes caían en el genérico de abajo y el usuario no tenía forma de saber
        // qué corregir sin pedirle a alguien que revisara storage/logs/laravel.log.
        if (
            str_contains($msg, 'No se pudo emparejar contra el PDF de Lendus') ||
            str_contains($msg, 'No se pudo determinar empleado/sucursal para')
        ) {
            return $msg;
        }

        return 'No se pudo generar la Radiografía. Revisa las fuentes cargadas, incidencias y configuración del reporte.';
    }

    /**
     * Indica si hace falta correr la auto-asignación de sucursales: true si algún
     * empleado con movimientos NOI en el periodo aún no tiene asignación
     * (evita un escaneo costoso cuando todos ya están asignados).
     *
     * @param  int  $periodId  Periodo a revisar.
     * @return bool true si hay empleados sin asignación.
     */
    private function shouldRunAutomatch(int $periodId): bool
    {
        $periodEmployeeIds = DB::table('fact_noi_movements')
            ->where('period_id', $periodId)
            ->whereNotNull('employee_id')
            ->distinct()
            ->pluck('employee_id');

        if ($periodEmployeeIds->isEmpty()) {
            return false;
        }

        $assigned = DB::table('employee_branch_assignments')
            ->where('period_id', $periodId)
            ->whereIn('employee_id', $periodEmployeeIds)
            ->count();

        return $assigned < $periodEmployeeIds->count();
    }

    /**
     * Retoma 21-sep-2026, Parte A — reemplaza la llamada bloqueante a
     * GastosExcelBranchResolverService::resolveForPeriodOrFail(). Usa la variante
     * NO throwing (resolveForPeriod()) y decide qué hacer con lo "sin_resolver" vía
     * AttributionRequirementService (hoy: nunca bloquea, ver esa clase) — nunca "continue"
     * silencioso: se deja constancia en PeriodIncident + metadata del run + log, y el monto
     * sigue contando en OPEX/Nómina (viene del PDF, no de este Excel).
     *
     * @param  GastosExcelBranchResolverService  $gastosExcelResolver  Resolver de sucursal de gastos Excel.
     * @param  AttributionRequirementService  $attributionRequirement  Regla de si la atribución es obligatoria.
     * @param  Period  $period  Periodo del reporte.
     * @param  PeriodSummary  $summary  Resumen del periodo (para registrar la incidencia).
     * @param  array  $dataIds  Periodos de datos (semanas base) a revisar.
     * @param  string  $reportType  Tipo de reporte (simple/comparativo).
     * @param  string  $scope  Alcance (general/sucursal/gestor).
     * @param  PeriodRadiographyRun  $run  Run en curso.
     *
     * @throws \RuntimeException Solo si la atribución fuera obligatoria para este tipo/alcance (hoy nunca).
     */
    private function resolveGastosExcelNonBlocking(
        GastosExcelBranchResolverService $gastosExcelResolver,
        AttributionRequirementService $attributionRequirement,
        Period $period,
        PeriodSummary $summary,
        array $dataIds,
        string $reportType,
        string $scope,
        PeriodRadiographyRun $run,
    ): void {
        try {
            $results = $gastosExcelResolver->resolveForPeriod($period, $dataIds);
        } catch (\Throwable $e) {
            Log::warning('GenerateRadiographyJob: GastosExcelBranchResolverService::resolveForPeriod() falló de forma inesperada (no bloqueante — el reporte sigue generándose).', [
                'period_id' => $period->id, 'run_id' => $run->id,
                'exception' => get_class($e), 'message' => $e->getMessage(),
            ]);

            return;
        }

        $unresolved = array_values(array_filter($results, fn (array $r) => $r['estado'] === 'sin_resolver'));
        if (empty($unresolved)) {
            return;
        }

        if ($attributionRequirement->requiresBranchAttribution($reportType, $scope)) {
            // Nunca ocurre hoy (ver AttributionRequirementService) — futuro-proof para
            // un caso donde esta atribución SÍ alimente un total financiero.
            $detail = collect($unresolved)->map(fn (array $r) => sprintf(
                '  - fact_expenses.id=%d | %s / %s | $%s | %s',
                $r['fact_expense_id'], $r['category'], $r['concept'], number_format($r['amount'], 2), $r['expense_date'] ?? 'sin fecha'
            ))->implode("\n");

            throw new \RuntimeException(
                'No se pudo emparejar contra el PDF de Lendus '.count($unresolved).
                " registro(s) del Excel de gastos del periodo {$period->label} — generación detenida:\n".$detail
            );
        }

        $count = count($unresolved);
        $total = round((float) array_sum(array_column($unresolved, 'amount')), 2);
        $message = "{$count} gasto(s) del Excel de Lendus por \$".number_format($total, 2).' no se pudieron emparejar '
            .'automáticamente contra el PDF (monto + fecha). Su monto ya cuenta en OPEX/Nómina y Capital Humano '
            .'(fuente autorizada: PDF de Lendus, resuelto al 100%) — solo queda pendiente el desglose informativo '
            .'por sucursal/gestor derivado del Excel para estos registros.';

        Log::warning('GenerateRadiographyJob: gastos Excel sin par en el PDF de Lendus (informativo, no bloqueante).', [
            'period_id' => $period->id, 'run_id' => $run->id, 'count' => $count, 'total' => $total,
            'fact_expense_ids' => array_column($unresolved, 'fact_expense_id'),
        ]);

        $this->recordAttributionIncident($summary, $run, 'gastos_excel_sin_par_pdf', $message, [
            'count' => $count, 'total' => $total, 'fact_expense_ids' => array_column($unresolved, 'fact_expense_id'),
        ]);
    }

    /**
     * Mismo criterio que resolveGastosExcelNonBlocking() para
     * FinanciamientoMotosAssignmentService::assignForPeriodOrFail() — el gasto de
     * Financiamiento de Motos/Cascos ya cuenta en "Nómina y Capital Humano" vía el PDF de
     * Lendus (ver accumulateNomina() en BranchRadiographyCalculator); esta resolución solo
     * enriquece el desglose informativo por empleado/sucursal del Excel.
     *
     * @param  FinanciamientoMotosAssignmentService  $motosAssignment  Servicio de vinculación de motos.
     * @param  AttributionRequirementService  $attributionRequirement  Regla de si la atribución es obligatoria.
     * @param  Period  $period  Periodo del reporte.
     * @param  PeriodSummary  $summary  Resumen del periodo (para la incidencia).
     * @param  array  $dataIds  Periodos de datos a revisar.
     * @param  string  $reportType  Tipo de reporte.
     * @param  string  $scope  Alcance del reporte.
     * @param  PeriodRadiographyRun  $run  Run en curso.
     *
     * @throws \RuntimeException Solo si la atribución fuera obligatoria (hoy nunca).
     */
    private function resolveMotosNonBlocking(
        FinanciamientoMotosAssignmentService $motosAssignment,
        AttributionRequirementService $attributionRequirement,
        Period $period,
        PeriodSummary $summary,
        array $dataIds,
        string $reportType,
        string $scope,
        PeriodRadiographyRun $run,
    ): void {
        try {
            $results = $motosAssignment->assignForPeriod($period, $dataIds);
        } catch (\Throwable $e) {
            Log::warning('GenerateRadiographyJob: FinanciamientoMotosAssignmentService::assignForPeriod() falló de forma inesperada (no bloqueante — el reporte sigue generándose).', [
                'period_id' => $period->id, 'run_id' => $run->id,
                'exception' => get_class($e), 'message' => $e->getMessage(),
            ]);

            return;
        }

        $unresolved = array_values(array_filter($results, fn (array $r) => $r['estado'] === 'sin_resolver'));
        if (empty($unresolved)) {
            return;
        }

        if ($attributionRequirement->requiresBranchAttribution($reportType, $scope)) {
            $detail = collect($unresolved)->map(fn (array $r) => sprintf(
                '  - fact_expenses.id=%d | %s | "%s" | $%s',
                $r['fact_expense_id'], $r['concept'], $r['nombre_original'], number_format($r['amount'], 2)
            ))->implode("\n");

            throw new \RuntimeException(
                'No se pudo determinar empleado/sucursal para '.count($unresolved).
                " registro(s) de Financiamiento de Motos/Cascos del periodo {$period->label} — generación detenida:\n".$detail
            );
        }

        $count = count($unresolved);
        $total = round((float) array_sum(array_column($unresolved, 'amount')), 2);
        $message = "{$count} registro(s) de Financiamiento de Motos/Cascos por \$".number_format($total, 2).' no se '
            .'pudieron vincular a un colaborador/sucursal por nombre. Su monto ya cuenta en Nómina y Capital Humano '
            .'(fuente autorizada: PDF de Lendus, resuelto al 100%) — solo queda pendiente el desglose informativo '
            .'por colaborador/sucursal para estos registros.';

        Log::warning('GenerateRadiographyJob: Financiamiento de Motos/Cascos sin identidad resuelta (informativo, no bloqueante).', [
            'period_id' => $period->id, 'run_id' => $run->id, 'count' => $count, 'total' => $total,
            'fact_expense_ids' => array_column($unresolved, 'fact_expense_id'),
        ]);

        $this->recordAttributionIncident($summary, $run, 'motos_cascos_sin_identidad', $message, [
            'count' => $count, 'total' => $total, 'fact_expense_ids' => array_column($unresolved, 'fact_expense_id'),
        ]);
    }

    /**
     * PROBLEMA 6 (mismo criterio que persistFilteredRunExport en MonthlyReportController):
     * registrar la incidencia es secundario respecto al reporte en sí — un fallo de BD
     * aquí jamás debe interrumpir la generación. Se deja constancia en dos lugares
     * independientes (PeriodIncident + metadata del run) para que sea visible desde
     * Incidencias y desde el detalle del run aunque uno de los dos falle.
     *
     * @param  PeriodSummary  $summary  Resumen del periodo.
     * @param  PeriodRadiographyRun  $run  Run en curso.
     * @param  string  $type  Tipo de incidencia (p. ej. gastos_excel_sin_par_pdf).
     * @param  string  $message  Mensaje explicativo en español.
     * @param  array  $context  Datos de soporte (conteo, total, ids de fact_expenses).
     */
    private function recordAttributionIncident(PeriodSummary $summary, PeriodRadiographyRun $run, string $type, string $message, array $context): void
    {
        try {
            PeriodIncident::query()->create([
                'period_summary_id' => $summary->id,
                'type' => $type,
                'severity' => 'warning',
                'message' => $message,
                'context' => $context,
            ]);
        } catch (\Throwable $incidentException) {
            Log::error('GenerateRadiographyJob: no se pudo registrar la incidencia de atribución (el reporte sigue siendo válido).', [
                'period_summary_id' => $summary->id, 'type' => $type,
                'exception' => get_class($incidentException), 'message' => $incidentException->getMessage(),
            ]);
        }

        try {
            $run->metadata = array_merge(is_array($run->metadata) ? $run->metadata : [], [$type => $context]);
            $run->save();
        } catch (\Throwable $metaException) {
            Log::error('GenerateRadiographyJob: no se pudo guardar la incidencia de atribución en metadata del run (el reporte sigue siendo válido).', [
                'run_id' => $run->id, 'type' => $type,
                'exception' => get_class($metaException), 'message' => $metaException->getMessage(),
            ]);
        }
    }
}
