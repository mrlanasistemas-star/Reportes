<?php

use App\Http\Controllers\ApiDocumentationController;
use App\Http\Controllers\BranchSettingsController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EfectividadCalculadoraController;
use App\Http\Controllers\EmployeeBranchAssignmentController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeIdentityController;
use App\Http\Controllers\EstadoResultadosAssetsController;
use App\Http\Controllers\EstadoResultadosComparativoController;
use App\Http\Controllers\EstadoResultadosConceptCatalogController;
use App\Http\Controllers\EstadoResultadosConceptTypeController;
use App\Http\Controllers\EstadoResultadosControlController;
use App\Http\Controllers\EstadoResultadosController;
use App\Http\Controllers\EstadoResultadosFinancialExpensesController;
use App\Http\Controllers\EstadoResultadosTaxesController;
use App\Http\Controllers\ExpenseReviewController;
use App\Http\Controllers\HardDataController;
use App\Http\Controllers\MesaControl\MesaControlController;
use App\Http\Controllers\MonthlyReportController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Okr\ResponsibleController as UserAdministrationController;
use App\Http\Controllers\Okr\RoleController as RoleAdministrationController;
use App\Http\Controllers\ParetoController;
use App\Http\Controllers\PeriodController;
use App\Http\Controllers\ReportUploadController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\SystemGuideController;
use App\Http\Controllers\ValidationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::redirect('/', '/login');

// SEO — robots.txt y sitemap.xml servidos por ruta (dominio desde APP_URL).
// Qué páginas son públicas/indexables: config/seo.php — ver docs/MANUAL-DESARROLLADOR.md.
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');

Route::middleware(['auth', 'verified'])->group(function () {
    // Módulo OKR (08-sep-2026) — dentro del MISMO grupo auth+verified que el
    // resto de Reportería, nunca autenticación aparte. Además de su regla propia
    // (EnsureOkrAccessEnabled) exige el módulo 'okr' (ver routes/okr.php).
    require __DIR__.'/okr.php';

    // Notificaciones internas persistentes (campana de la cabecera). Solo las del
    // propio usuario; los trabajos activos de Reportería solo se incluyen para
    // roles gerenciales (ver NotificationController).
    Route::prefix('notificaciones')
        ->name('notifications.')
        ->group(function () {
            Route::get('/', [NotificationController::class, 'index'])->name('index');
            Route::post('/leidas', [NotificationController::class, 'markAllRead'])->name('read-all');
            Route::post('/{notification}/leida', [NotificationController::class, 'markRead'])->name('read');
        });

    // Documentación de la API (14-oct-2026): solo admin, por enlace directo —
    // deliberadamente fuera del sidebar (ver ApiDocumentationController).
    Route::get('/documentacion-api', [ApiDocumentationController::class, 'index'])->name('api-docs.index');

    // 16-oct-2026 — bienvenida al recorrido vista POR USUARIO (antes solo en
    // localStorage y reaparecía en cada inicio de sesión). Sin módulo: aplica a todos.
    Route::post('/guia-sistema/bienvenida-vista', [SystemGuideController::class, 'markWelcomeSeen'])->name('guia-sistema.welcome-seen');

    Route::prefix('guia-sistema')
        ->name('guia-sistema.')
        ->group(function () {
            Route::get('/', [SystemGuideController::class, 'index'])->name('index');
            Route::get('/pdf', [SystemGuideController::class, 'pdf'])->name('pdf');
        });

    // Acceso por módulo (14-oct-2026): cada bloque exige su módulo — qué módulos
    // ve cada rol se configura en "Usuarios y accesos" (ModuleAccessService). El
    // admin ve todo siempre. Reemplaza al antiguo EnsureReporteriaAccess fijo.
    Route::middleware('module:dashboard')->group(function () {
        // Cierre 17-sep-2026 ronda 4 — el Dashboard ahora resume el periodo más reciente
        // con radiografía generada (antes era una página estática sin datos). Ver
        // DashboardController — misma fuente (RadiografiaExportService) que Web/Excel/PDF.
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/dashboard-data', [DashboardController::class, 'data'])->name('dashboard.data');
        Route::get('/dashboard-trend', [DashboardController::class, 'trend'])->name('dashboard.trend');
        // PDF del Dashboard (15-oct-2026): KPI + gráficas del periodo/sucursal elegidos
        // (antes el botón descargaba la Radiografía completa). Mismo permiso de
        // exportación que tenía el enlace anterior.
        Route::get('/dashboard/exportar.pdf', [DashboardController::class, 'exportPdf'])->middleware('permission:reportes,exportar')->name('dashboard.export-pdf');
        // Fase 7.3 — Excel del Dashboard: mismo alcance, mismos datos y MISMO permiso que el PDF.
        Route::get('/dashboard/exportar.xlsx', [DashboardController::class, 'exportExcel'])->middleware('permission:reportes,exportar')->name('dashboard.export-excel');
        // Alias 'home' — el scaffolding de auth (login/logout/verificación/tests de
        // ejemplo) espera route('home') por convención de Laravel; este proyecto no tenía
        // ese nombre registrado, lo que rompía AuthenticationTest/
        // VerificationNotificationTest/ProfileUpdateTest/ExampleTest con "Route [home] not
        // defined." Debe responder 200 directamente (no un redirect), y en una URI PROPIA:
        // registrar dos rutas con la MISMA URI '/dashboard' (una named 'dashboard', otra
        // 'home') hace que Laravel pierda la resolución por nombre de la primera —
        // confirmado con `php artisan route:list --name=dashboard` (vacío) tras probarlo.
        Route::get('/home', [DashboardController::class, 'index'])->name('home');
    });

    Route::prefix('historico-general')
        ->middleware('module:carga')
        ->name('historico-general.')
        ->group(function () {
            Route::get('/', [ReportUploadController::class, 'index'])->name('index');
            Route::post('/', [ReportUploadController::class, 'store'])->middleware('permission:carga,subir')->name('store');
            Route::delete('/{reportUpload}', [ReportUploadController::class, 'destroy'])->middleware('permission:carga,eliminar')->name('destroy');
            Route::get('/{reportUpload}/descargar', [ReportUploadController::class, 'download'])->middleware('permission:carga,descargar')->name('download');
            Route::post('/{reportUpload}/analizar', [ReportUploadController::class, 'analyze'])->middleware('permission:carga,subir')->name('analyze');
            Route::post('/{period}/actualizar-bd', [ReportUploadController::class, 'updateDatabase'])->middleware('permission:carga,procesar')->name('update-database');
            Route::post('/{period}/actualizacion-bd/cancelar', [ReportUploadController::class, 'cancelDatabaseUpdate'])->middleware('permission:carga,procesar')->name('cancel-database-update');
            Route::post('/{period}/actualizacion-bd/limpiar', [ReportUploadController::class, 'clearStuckDatabaseUpdate'])->middleware('permission:carga,procesar')->name('clear-stuck-database-update');
            Route::get('/{period}/actualizacion-bd/progreso', [ReportUploadController::class, 'loadProgressStatus'])->name('load-progress-status');
            Route::post('/{period}/actualizacion-bd/procesar-ahora', [ReportUploadController::class, 'processNow'])->middleware('permission:carga,procesar')->name('process-now');
            Route::post('/{period}/actualizacion-bd/reencolar', [ReportUploadController::class, 'requeueRun'])->middleware('permission:carga,procesar')->name('requeue-run');
            Route::get('/{period}/incidencias', [ReportUploadController::class, 'incidents'])->name('incidents');
            Route::get('/{period}/colaboradores', [ReportUploadController::class, 'periodEmployeesForConfig'])->name('period-employees');
            Route::post('/{period}/incidencias/{incident}/resolver', [ReportUploadController::class, 'resolveIncident'])->middleware('permission:carga,procesar')->name('incidents.resolve');
            Route::post('/{period}/incidencias/refrescar', [ReportUploadController::class, 'refreshIncidents'])->middleware('permission:carga,procesar')->name('incidents.refresh');
            Route::get('/{period}/personas-sin-sucursal', [ReportUploadController::class, 'personasSinSucursal'])->name('personas-sin-sucursal');
            Route::post('/{period}/personas-sin-sucursal/confirmar-coincidencia', [ReportUploadController::class, 'confirmarCoincidencia'])->middleware('permission:carga,procesar')->name('personas-sin-sucursal.confirmar');
            // Revisión de gastos (opcional, 23-nov-2026): desglose + decisiones manuales antes de generar.
            Route::get('/{period}/revision-gastos', [ExpenseReviewController::class, 'index'])->name('expense-review.index');
            Route::get('/{period}/revision-gastos/opciones', [ExpenseReviewController::class, 'filterOptions'])->name('expense-review.filter-options');
            Route::get('/{period}/revision-gastos/conceptos', [ExpenseReviewController::class, 'concepts'])->name('expense-review.concepts');
            Route::get('/{period}/revision-gastos/{expense}/bitacora', [ExpenseReviewController::class, 'history'])->whereNumber('expense')->name('expense-review.history');
            Route::post('/{period}/revision-gastos/decisiones', [ExpenseReviewController::class, 'saveDecisions'])->middleware('permission:carga,procesar')->name('expense-review.decisions');
            Route::post('/{period}/revision-gastos/conceptos', [ExpenseReviewController::class, 'saveConcept'])->middleware('permission:carga,procesar')->name('expense-review.concepts.save');
            Route::post('/{period}/coincidencias/descartar', [ReportUploadController::class, 'descartarCoincidencia'])->middleware('permission:carga,procesar')->name('coincidencias.descartar');
            Route::post('/{period}/incidencias/ubicacion-pendiente/resolver', [ReportUploadController::class, 'resolvePendingLocation'])->middleware('permission:carga,procesar')->name('incidents.resolve-location');
            Route::post('/{period}/generar-radiografia', [ReportUploadController::class, 'generateRadiography'])->middleware('permission:carga,generar')->name('generate-radiography');
            Route::get('/{period}/generar-reporte/progreso', [ReportUploadController::class, 'generationProgress'])->name('generation-progress');
            Route::post('/{period}/generar-reporte/cancelar', [ReportUploadController::class, 'cancelGeneration'])->middleware('permission:carga,generar')->name('cancel-generation');
            Route::post('/{period}/generar-reporte/procesar-ahora', [ReportUploadController::class, 'processGenerationNow'])->middleware('permission:carga,generar')->name('process-generation-now');
            Route::post('/{period}/procesar-fuentes-pendientes', [ReportUploadController::class, 'processPendingSources'])->middleware('permission:carga,procesar')->name('process-pending-sources');
            Route::post('/{period}/reprocesar-fuentes-con-error', [ReportUploadController::class, 'reprocessFailedSources'])->middleware('permission:carga,procesar')->name('reprocess-failed-sources');
            Route::post('/{period}/reprocesar-todo', [ReportUploadController::class, 'reprocessAll'])->middleware('permission:carga,procesar')->name('reprocess-all');
        });

    Route::prefix('periodos')
        ->middleware('module:periodos')
        ->name('periodos.')
        ->group(function () {
            Route::get('/', [PeriodController::class, 'index'])->name('index');
            Route::post('/', [PeriodController::class, 'store'])->middleware('permission:periodos,crear')->name('store');
            // Nombre manual (23-nov-2026): solo la etiqueta, nunca id/fechas/relaciones.
            Route::patch('/{period}/nombre', [PeriodController::class, 'rename'])->middleware('permission:periodos,crear')->name('rename');
            Route::delete('/{period}', [PeriodController::class, 'destroy'])->middleware('permission:periodos,eliminar')->name('destroy');
            Route::post('/{period}/close', [PeriodController::class, 'close'])->middleware('permission:periodos,cerrar')->name('close');
            Route::post('/{period}/open', [PeriodController::class, 'open'])->middleware('permission:periodos,cerrar')->name('open');
        });

    Route::prefix('asignaciones-empleado-sucursal')
        ->middleware('module:colaboradores')
        ->name('asignaciones-empleado-sucursal.')
        ->group(function () {
            Route::get('/', [EmployeeBranchAssignmentController::class, 'index'])->name('index');
            Route::get('/pendientes', [EmployeeBranchAssignmentController::class, 'pending'])->name('pending');
            Route::post('/match-automatico', [EmployeeBranchAssignmentController::class, 'autoMatch'])->middleware('permission:colaboradores,editar')->name('auto-match');
            Route::post('/movimientos/{period}/conciliar', [EmployeeBranchAssignmentController::class, 'reviewMovement'])->middleware('permission:colaboradores,conciliar')->name('review-movement');
            Route::post('/movimientos/{period}/conciliar-lote', [EmployeeBranchAssignmentController::class, 'reviewMovements'])->middleware('permission:colaboradores,conciliar')->name('review-movements');
            // Identidades (14-dic-2026): unir / separar personas que el sistema no juntó.
            Route::get('/identidades/{period}', [EmployeeIdentityController::class, 'review'])->name('identities.review');
            Route::post('/identidades/unir', [EmployeeIdentityController::class, 'merge'])->middleware('permission:colaboradores,editar')->name('identities.merge');
            Route::post('/identidades/separar', [EmployeeIdentityController::class, 'separate'])->middleware('permission:colaboradores,editar')->name('identities.separate');
            Route::delete('/identidades/unir/{alias}', [EmployeeIdentityController::class, 'undo'])->middleware('permission:colaboradores,editar')->name('identities.undo');
            Route::post('/identidades/vacantes', [EmployeeIdentityController::class, 'markVacancy'])->middleware('permission:colaboradores,editar')->name('identities.vacancy');
            Route::delete('/identidades/vacantes/{vacancy}', [EmployeeIdentityController::class, 'unmarkVacancy'])->middleware('permission:colaboradores,editar')->name('identities.vacancy-undo');
            Route::post('/identidades/vacantes/{vacancy}/coberturas', [EmployeeIdentityController::class, 'addCoverage'])->middleware('permission:colaboradores,editar')->name('identities.coverage');
            Route::delete('/identidades/coberturas/{coverage}', [EmployeeIdentityController::class, 'removeCoverage'])->middleware('permission:colaboradores,editar')->name('identities.coverage-undo');
            Route::post('/{assignment}/match-manual', [EmployeeBranchAssignmentController::class, 'manualMatch'])->middleware('permission:colaboradores,editar')->name('manual-match');
            Route::put('/{assignment}', [EmployeeBranchAssignmentController::class, 'update'])->middleware('permission:colaboradores,editar')->name('update');
        });

    Route::prefix('empleados')
        ->middleware('module:colaboradores')
        ->name('empleados.')
        ->group(function () {
            Route::post('/batch-asignar-sucursal', [EmployeeController::class, 'batchAssignBranch'])->middleware('permission:colaboradores,editar')->name('batch-assign-branch');
            Route::post('/{employee}/asignar-sucursal', [EmployeeController::class, 'assignBranch'])->middleware('permission:colaboradores,editar')->name('assign-branch');
            Route::post('/{employee}/puesto', [EmployeeController::class, 'updatePosition'])->middleware('permission:colaboradores,editar')->name('update-position');
        });

    Route::prefix('validaciones')
        ->middleware('module:reportes')
        ->name('validaciones.')
        ->group(function () {
            Route::get('/', [ValidationController::class, 'index'])->name('index');
        });

    // Rentabilidad individual (antes «Datos duros», 26-nov-2026; renombrado 30-nov-2026) —
    // cifras finales por colaborador y periodo sin abrir la radiografía completa. Módulo
    // propio en Roles y permisos; el alcance (su sucursal / todas) lo decide ProfitabilityScope.
    Route::prefix('rentabilidad-individual')
        ->middleware('module:rentabilidad')
        ->name('rentabilidad.')
        ->group(function () {
            Route::get('/', [HardDataController::class, 'index'])->name('index');
            Route::get('/periodos/{period}', [HardDataController::class, 'data'])->name('data');
            Route::get('/periodos/{period}/exportar/{format}', [HardDataController::class, 'export'])->whereIn('format', ['excel', 'pdf'])->middleware('permission:rentabilidad,exportar')->name('export');
            Route::get('/colaboradores/{employee}/historial', [HardDataController::class, 'history'])->name('history');
            // Foto del colaborador (People). La firma del enlace la emite el servidor solo para
            // las filas que el usuario puede ver; sin firma válida responde 404.
            Route::get('/fotos/{person}/{version}/{signature}', [HardDataController::class, 'photo'])
                ->where(['person' => '[0-9]+', 'version' => '[A-Za-z0-9]+', 'signature' => '[a-f0-9]+'])->name('photo');
        });

    // Categorías (09-dic-2026) — reglas de categoría de sucursales (mínimos de EBITDA) y de
    // colaboradores (esquemas por puesto). Cambios solo con permission:categorias,editar.
    // 14-dic-2026 — Sucursales oficiales y su vigencia (apertura / cierre).
    Route::prefix('sucursales')
        ->middleware('module:sucursales')
        ->name('sucursales.')
        ->group(function () {
            Route::get('/', [BranchSettingsController::class, 'index'])->name('index');
            Route::put('/{branch}', [BranchSettingsController::class, 'update'])->middleware('permission:sucursales,editar')->name('update');
            Route::get('/{branch}/datos', [BranchSettingsController::class, 'dataPreview'])->name('data');
            Route::post('/{branch}/borrar-datos', [BranchSettingsController::class, 'purgeData'])->middleware('permission:sucursales,editar')->name('purge');
        });

    Route::prefix('categorias')
        ->middleware('module:categorias')
        ->name('categorias.')
        ->group(function () {
            Route::get('/', [CategoryController::class, 'index'])->name('index');
            Route::post('/vista-previa', [CategoryController::class, 'preview'])->name('preview');
            Route::middleware('permission:categorias,editar')->group(function () {
                Route::put('/sucursales', [CategoryController::class, 'updateBranch'])->name('branch.update');
                Route::post('/sucursales/restablecer', [CategoryController::class, 'restoreBranch'])->name('branch.restore');
                Route::post('/colaboradores', [CategoryController::class, 'storeEmployee'])->name('employee.store');
                Route::put('/colaboradores/{scheme}', [CategoryController::class, 'updateEmployee'])->name('employee.update');
                Route::delete('/colaboradores/{scheme}', [CategoryController::class, 'destroyEmployee'])->name('employee.destroy');
            });
        });

    // Análisis de Pareto (30-nov-2026) — qué sucursales (y qué gestores de cada sucursal)
    // concentran el 80% del EBITDA, la recuperación, la colocación, los clientes y el OPEX.
    // Módulo propio; el alcance (su sucursal / todas) lo decide ModuleBranchScope.
    Route::prefix('analisis-pareto')
        ->middleware('module:pareto')
        ->name('pareto.')
        ->group(function () {
            Route::get('/', [ParetoController::class, 'index'])->name('index');
            Route::get('/datos', [ParetoController::class, 'data'])->name('data');
            Route::get('/exportar', [ParetoController::class, 'export'])->middleware('permission:pareto,exportar')->name('export');
        });

    // Mesa de Control (30-nov-2026) — panel de Gerencia y tablero por analista leídos de la API
    // v1 de Chat Manager (solo lectura, servidor a servidor; ver MesaControlController). Área
    // central: sin alcance por sucursal. Los /datos/* son JSON para que la pantalla refiltre.
    Route::prefix('mesa-de-control')
        ->middleware('module:mesa_control')
        ->name('mesa-control.')
        ->group(function () {
            Route::get('/', [MesaControlController::class, 'index'])->name('index');
            Route::get('/analistas/{analyst}', [MesaControlController::class, 'analyst'])->whereNumber('analyst')->name('analyst');
            Route::get('/datos/equipo', [MesaControlController::class, 'teamData'])->name('team-data');
            Route::get('/datos/analistas/{analyst}', [MesaControlController::class, 'analystData'])->whereNumber('analyst')->name('analyst-data');
            Route::get('/datos/pareto', [MesaControlController::class, 'paretoData'])->name('pareto-data');
            Route::get('/datos/solicitudes', [MesaControlController::class, 'requestsData'])->name('requests-data');
            Route::get('/datos/filtros', [MesaControlController::class, 'filtersData'])->name('filters-data');
            Route::get('/exportar/excel', [MesaControlController::class, 'export'])->middleware('permission:mesa_control,exportar')->name('export');
            // Tablero de una página (PDF carta horizontal / PNG / vista previa HTML), mismo permiso.
            Route::middleware('permission:mesa_control,exportar')->group(function () {
                Route::get('/exportar/tablero/equipo/{format}', [MesaControlController::class, 'teamSheet'])->whereIn('format', ['pdf', 'png', 'html'])->name('sheet.team');
                Route::get('/exportar/tablero/pareto/{format}', [MesaControlController::class, 'paretoSheet'])->whereIn('format', ['pdf', 'png', 'html'])->name('sheet.pareto');
                Route::get('/exportar/tablero/analistas/{analyst}/{format}', [MesaControlController::class, 'analystSheet'])->whereNumber('analyst')->whereIn('format', ['pdf', 'png', 'html'])->name('sheet.analyst');
            });
        });

    // Ruta anterior: los enlaces guardados a /datos-duros siguen funcionando.
    Route::get('/datos-duros/{any?}', fn (Request $request, ?string $any = null) => redirect(
        '/rentabilidad-individual'.($any ? '/'.$any : '').($request->getQueryString() ? '?'.$request->getQueryString() : ''),
        301,
    ))->where('any', '.*');

    Route::prefix('reportes-mensuales')
        ->middleware('module:reportes')
        ->name('reportes-mensuales.')
        ->group(function () {
            Route::get('/', [MonthlyReportController::class, 'index'])->name('index');
            // Comparativo web interactivo (Parte B, cierre 17-sep-2026) — declaradas ANTES de
            // '/{period}' a propósito: esa ruta hace binding por ID y "comparativo"/
            // "comparativo-data" tienen la misma forma de un solo segmento, así que deben
            // ganar la prioridad de coincidencia por orden de declaración.
            Route::get('/comparativo', [MonthlyReportController::class, 'comparativoPage'])->name('comparativo');
            Route::get('/comparativo-data', [MonthlyReportController::class, 'comparativoData'])->name('comparativo-data');
            Route::get('/comparativo-empleados', [MonthlyReportController::class, 'comparativoEmployeesLookup'])->name('comparativo-employees-lookup');
            Route::get('/{period}', [MonthlyReportController::class, 'show'])->name('show');
            Route::post('/{period}/consolidar', [MonthlyReportController::class, 'consolidate'])->middleware('permission:reportes,editar')->name('consolidate');
            Route::get('/{period}/estado-radiografia', [MonthlyReportController::class, 'status'])->name('status');
            Route::get('/{period}/preview', [MonthlyReportController::class, 'previewPage'])->name('preview');
            Route::get('/{period}/scoped-data', [MonthlyReportController::class, 'scopedData'])->name('scoped-data');
            Route::post('/{period}/saldo-inicial', [MonthlyReportController::class, 'updateSaldoInicial'])->middleware('permission:reportes,editar')->name('update-saldo-inicial');
            Route::get('/{period}/radiografia.xlsx', [MonthlyReportController::class, 'exportRadiography'])->middleware('permission:reportes,exportar')->name('export-radiography');
            Route::get('/{period}/radiografia.pdf', [MonthlyReportController::class, 'exportRadiographyPdf'])->middleware('permission:reportes,exportar')->name('export-radiography-pdf');
            Route::get('/{period}/export-filtrado.xlsx', [MonthlyReportController::class, 'exportFilteredRadiography'])->middleware('permission:reportes,exportar')->name('export-filtered-radiography');
            Route::get('/{period}/export-filtrado.pdf', [MonthlyReportController::class, 'exportFilteredRadiographyPdf'])->middleware('permission:reportes,exportar')->name('export-filtered-radiography-pdf');
            Route::get('/{period}/colaboradores.xlsx', [MonthlyReportController::class, 'exportEmployeesHistorico'])->middleware('permission:colaboradores,exportar')->name('export-employees-historico');
            Route::get('/{period}/consolidado.csv', [MonthlyReportController::class, 'exportSummary'])->middleware('permission:reportes,exportar')->name('export-summary');
            // Descargas/"Ver" ligadas a un run específico (identidad real: simple vs
            // comparativo vs por sucursal/gestor) — nunca caen al reporte simple del
            // periodo aunque el run pedido sea un comparativo.
            Route::get('/runs/{run}/excel', [MonthlyReportController::class, 'downloadRunExcel'])->middleware('permission:reportes,exportar')->name('run-excel');
            Route::get('/runs/{run}/pdf', [MonthlyReportController::class, 'downloadRunPdf'])->middleware('permission:reportes,exportar')->name('run-pdf');
            Route::get('/runs/{run}/ver', [MonthlyReportController::class, 'viewRun'])->name('run-ver');
        });

    // Calculadora de Efectividad de Cobranza — flujo único y efímero (sin BD):
    // subir → validar → calcular → exportar → eliminar temporales.
    Route::prefix('efectividad-cobranza')
        ->middleware('module:efectividad')
        ->name('efectividad-cobranza.')
        ->controller(EfectividadCalculadoraController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/calculadora/archivos', 'upload')->middleware(['throttle:120,1', 'permission:efectividad,calcular'])->name('upload');
            Route::delete('/calculadora/{token}/archivos/{archivo}', 'removeFile')->middleware('permission:efectividad,calcular')->name('remove-file');
            Route::post('/calculadora/{token}/limpiar', 'clear')->middleware('permission:efectividad,calcular')->name('clear');
            Route::post('/calculadora/{token}/calcular', 'calculate')->middleware(['throttle:30,1', 'permission:efectividad,calcular'])->name('calculate');
            Route::get('/calculadora/{token}/vista', 'view')->name('view');
            Route::get('/calculadora/{token}/exportar/{formato}', 'export')->whereIn('formato', ['pdf', 'png'])->middleware(['throttle:20,1', 'permission:efectividad,exportar'])->name('export');
            // Excel con su propio permiso (efectividad,exportar_excel) para designar por rol
            // quién ve el botón; mismo formato que el PDF/imagen (hoja EFECTIVIDAD de la macro V4).
            Route::get('/calculadora/{token}/exportar-excel', 'exportExcel')->middleware(['throttle:20,1', 'permission:efectividad,exportar_excel'])->name('export-excel');
        });

    // Estado de Resultados gerencial (05-nov-2026) — módulo propio: NO toca Radiografía.
    // Tres EBITDA (sucursales / corporativo / final), conciliación de estados de cuenta
    // contra ERP, clasificación auditable, ajustes contables y exportes Excel/PDF que
    // leen el MISMO dataset canónico (EstadoResultadosDatasetBuilder).
    Route::prefix('estado-resultados')
        ->middleware('module:estado_resultados')
        ->name('estado-resultados.')
        ->controller(EstadoResultadosController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            // Página de consulta: cómo se arma la cascada (antes de las rutas /{period}/...).
            Route::get('/como-se-calcula', 'guide')->name('guide');
            Route::get('/{period}/dataset', 'dataset')->name('dataset');
            Route::get('/{period}/historial-clasificacion', 'history')->name('history');
            Route::get('/{period}/ajustes/historial', 'adjustmentLogs')->name('adjustment-logs');
            Route::post('/{period}/cargas', 'upload')->middleware(['throttle:30,1', 'permission:estado_resultados,cargar'])->name('upload');
            Route::post('/{period}/cargas/noi-corporativo', 'uploadPayroll')->middleware(['throttle:30,1', 'permission:estado_resultados,cargar'])->name('upload-payroll');
            // 02-dic-2026 — NOI de corporativo en dos ranuras (NOI fiscal + NOI): quitar el archivo de una.
            Route::delete('/{period}/cargas/noi-corporativo/{variant}', 'removePayroll')->whereIn('variant', ['fiscal', 'noi'])->middleware(['throttle:30,1', 'permission:estado_resultados,cargar'])->name('remove-payroll');
            // 20-nov-2026 — quitar el «Archivo 2 (opcional)» de una cuenta (el archivo 1 sólo se sustituye).
            Route::delete('/{period}/cargas/{slot}/archivo/{part}', 'removeUploadPart')->whereIn('slot', ['administrativa', 'excedentes'])->whereNumber('part')->middleware(['throttle:30,1', 'permission:estado_resultados,cargar'])->name('remove-upload-part');
            Route::post('/{period}/procesar', 'process')->middleware(['throttle:20,1', 'permission:estado_resultados,procesar'])->name('process');
            // 23-nov-2026 — procesar/aprobar corren en cola: estado de la tarea (polling liviano).
            Route::get('/{period}/tareas', 'activeTasks')->whereNumber('period')->middleware('throttle:120,1')->name('tasks');
            Route::get('/{period}/tareas/{task}', 'task')->whereNumber('period')->whereNumber('task')->middleware('throttle:120,1')->name('task');
            Route::post('/{period}/clasificar', 'classify')->middleware('permission:estado_resultados,clasificar')->name('classify');
            Route::post('/{period}/aceptar-sugerencias', 'acceptSuggestions')->middleware('permission:estado_resultados,clasificar')->name('accept-suggestions');
            Route::put('/{period}/ajustes', 'saveAdjustment')->middleware('permission:estado_resultados,ajustes')->name('adjustments');
            Route::get('/{period}/exportar/excel', 'exportExcel')->middleware(['throttle:20,1', 'permission:estado_resultados,exportar'])->name('export-excel');
            Route::get('/{period}/exportar/pdf', 'exportPdf')->middleware(['throttle:20,1', 'permission:estado_resultados,exportar'])->name('export-pdf');
            // 06-nov-2026 — gobierno: intentos de carga, aprobación/versiones y detalle restringido.
            Route::get('/{period}/cargas/intentos', 'uploadAttempts')->middleware('permission:estado_resultados,cargar')->name('upload-attempts');
            Route::get('/{period}/versiones', 'versions')->name('versions');
            Route::post('/{period}/aprobar', 'approve')->middleware(['throttle:10,1', 'permission:estado_resultados,aprobar'])->name('approve');
            Route::post('/{period}/nueva-version', 'openNewVersion')->middleware(['throttle:10,1', 'permission:estado_resultados,aprobar'])->name('new-version');
            Route::get('/{period}/detalle/nomina', 'payrollDetail')->middleware('permission:estado_resultados,ver_nomina')->name('payroll-detail');
            Route::get('/{period}/detalle/dg', 'dgDetail')->middleware('permission:estado_resultados,ver_dg')->name('dg-detail');
            // 06-nov-2026 — comparativas (anterior, año anterior, evolución, acumulado, sucursales,
            // personalizado) + series de gráficas: fuente única para web, PDF y Excel.
            Route::get('/{period}/comparativas', [EstadoResultadosComparativoController::class, 'show'])->middleware('throttle:60,1')->name('comparatives');
            // 20-nov-2026 — control total de la Validación: filas de los archivos que aportan al periodo
            // fuera de su dataset (otro periodo, repetidas, sin periodo, no guardadas) + Excel de la lista.
            Route::get('/{period}/control-movimientos', [EstadoResultadosControlController::class, 'movements'])->whereNumber('period')->middleware('throttle:60,1')->name('control-movements');
            Route::get('/{period}/control-movimientos/exportar', [EstadoResultadosControlController::class, 'export'])->whereNumber('period')->middleware(['throttle:20,1', 'permission:estado_resultados,exportar'])->name('control-movements-export');
            // 24-nov-2026 — pendientes agrupados por concepto + clasificación masiva segura (vista previa → confirmar) y deshacer.
            Route::get('/{period}/control-movimientos/grupos', [EstadoResultadosControlController::class, 'groups'])->whereNumber('period')->middleware('throttle:60,1')->name('control-groups');
            Route::post('/{period}/control-movimientos/grupos/vista-previa', [EstadoResultadosControlController::class, 'groupPreview'])->whereNumber('period')->middleware(['throttle:60,1', 'permission:estado_resultados,clasificar'])->name('control-groups-preview');
            Route::post('/{period}/control-movimientos/grupos/clasificar', [EstadoResultadosControlController::class, 'groupClassify'])->whereNumber('period')->middleware(['throttle:30,1', 'permission:estado_resultados,clasificar'])->name('control-groups-classify');
            Route::post('/{period}/control-movimientos/deshacer', [EstadoResultadosControlController::class, 'revert'])->whereNumber('period')->middleware(['throttle:30,1', 'permission:estado_resultados,clasificar'])->name('control-revert');
            // 20-nov-2026 — catálogo de conceptos (GLOBAL): texto del estado de cuenta → concepto del reporte.
            // Lectura con el módulo; escritura y vista previa con estado_resultados,catalogo. Se aplica al procesar.
            Route::get('/catalogo-conceptos', [EstadoResultadosConceptCatalogController::class, 'index'])->name('concept-catalog.index');
            Route::post('/catalogo-conceptos', [EstadoResultadosConceptCatalogController::class, 'store'])->middleware('permission:estado_resultados,catalogo')->name('concept-catalog.store');
            Route::put('/catalogo-conceptos/{rule}', [EstadoResultadosConceptCatalogController::class, 'update'])->whereNumber('rule')->middleware('permission:estado_resultados,catalogo')->name('concept-catalog.update');
            Route::patch('/catalogo-conceptos/{rule}/estado', [EstadoResultadosConceptCatalogController::class, 'toggle'])->whereNumber('rule')->middleware('permission:estado_resultados,catalogo')->name('concept-catalog.toggle');
            Route::delete('/catalogo-conceptos/{rule}', [EstadoResultadosConceptCatalogController::class, 'destroy'])->whereNumber('rule')->middleware('permission:estado_resultados,catalogo')->name('concept-catalog.destroy');
            Route::get('/catalogo-conceptos/{rule}/historial', [EstadoResultadosConceptCatalogController::class, 'logs'])->whereNumber('rule')->name('concept-catalog.logs');
            Route::post('/{period}/catalogo-conceptos/vista-previa', [EstadoResultadosConceptCatalogController::class, 'preview'])->middleware(['throttle:60,1', 'permission:estado_resultados,catalogo'])->name('concept-catalog.preview');
            // 02-dic-2026 — tipos de gasto e ingreso (GLOBAL): a qué sección del ER va cada tipo.
            // Lectura con el módulo (los diálogos de clasificación los ofrecen); escritura con estado_resultados,catalogo.
            Route::get('/tipos-concepto', [EstadoResultadosConceptTypeController::class, 'index'])->name('concept-types.index');
            Route::post('/tipos-concepto', [EstadoResultadosConceptTypeController::class, 'store'])->middleware('permission:estado_resultados,catalogo')->name('concept-types.store');
            Route::put('/tipos-concepto/{type}', [EstadoResultadosConceptTypeController::class, 'update'])->whereNumber('type')->middleware('permission:estado_resultados,catalogo')->name('concept-types.update');
            Route::patch('/tipos-concepto/{type}/estado', [EstadoResultadosConceptTypeController::class, 'toggle'])->whereNumber('type')->middleware('permission:estado_resultados,catalogo')->name('concept-types.toggle');
            Route::delete('/tipos-concepto/{type}', [EstadoResultadosConceptTypeController::class, 'destroy'])->whereNumber('type')->middleware('permission:estado_resultados,catalogo')->name('concept-types.destroy');
            Route::get('/tipos-concepto/{type}/historial', [EstadoResultadosConceptTypeController::class, 'logs'])->whereNumber('type')->name('concept-types.logs');
            // 20-nov-2026 — gastos financieros: intereses LEROM/BBVA desde la tabla de amortización.
            Route::get('/{period}/gastos-financieros', [EstadoResultadosFinancialExpensesController::class, 'show'])->whereNumber('period')->name('financial-expenses');
            Route::get('/creditos/plantilla-amortizacion', [EstadoResultadosFinancialExpensesController::class, 'template'])->middleware('throttle:30,1')->name('amortization-template');
            Route::post('/creditos/{credit}/amortizacion', [EstadoResultadosFinancialExpensesController::class, 'upload'])->where('credit', '[a-z0-9_]+')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('amortization-upload');
            // 01-dic-2026 — impuestos pagados: subir → vista previa → confirmar; periodo fiscal y clasificación de lo que no tiene regla.
            Route::get('/{period}/impuestos', [EstadoResultadosTaxesController::class, 'show'])->whereNumber('period')->middleware('throttle:60,1')->name('taxes');
            Route::post('/{period}/impuestos/vista-previa', [EstadoResultadosTaxesController::class, 'preview'])->whereNumber('period')->middleware(['throttle:30,1', 'permission:estado_resultados,cargar'])->name('taxes-preview');
            Route::post('/{period}/impuestos/confirmar', [EstadoResultadosTaxesController::class, 'confirm'])->whereNumber('period')->middleware(['throttle:30,1', 'permission:estado_resultados,cargar'])->name('taxes-confirm');
            Route::post('/{period}/impuestos/periodo-fiscal', [EstadoResultadosTaxesController::class, 'fiscalPeriod'])->whereNumber('period')->middleware(['throttle:60,1', 'permission:estado_resultados,ajustes'])->name('taxes-fiscal');
            Route::post('/{period}/impuestos/clasificar', [EstadoResultadosTaxesController::class, 'classify'])->whereNumber('period')->middleware(['throttle:60,1', 'permission:estado_resultados,ajustes'])->name('taxes-classify');
            // 02-dic-2026 — activos: depreciación/amortización automática por periodo (alimenta D&A en Ajustes).
            // Lectura con el módulo; altas, cambios, bajas y vínculos con estado_resultados,ajustes.
            Route::get('/{period}/activos', [EstadoResultadosAssetsController::class, 'show'])->whereNumber('period')->middleware('throttle:60,1')->name('assets');
            Route::post('/{period}/activos', [EstadoResultadosAssetsController::class, 'store'])->whereNumber('period')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('assets-store');
            Route::post('/{period}/activos/{asset}/ligar', [EstadoResultadosAssetsController::class, 'link'])->whereNumber('period')->whereNumber('asset')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('assets-link');
            Route::get('/activos/{asset}/calendario', [EstadoResultadosAssetsController::class, 'schedule'])->whereNumber('asset')->middleware('throttle:60,1')->name('assets-schedule');
            Route::put('/activos/{asset}', [EstadoResultadosAssetsController::class, 'update'])->whereNumber('asset')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('assets-update');
            Route::post('/activos/{asset}/baja', [EstadoResultadosAssetsController::class, 'dispose'])->whereNumber('asset')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('assets-dispose');
            Route::post('/activos/{asset}/reactivar', [EstadoResultadosAssetsController::class, 'reactivate'])->whereNumber('asset')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('assets-reactivate');
            Route::delete('/activos/{asset}', [EstadoResultadosAssetsController::class, 'destroy'])->whereNumber('asset')->middleware(['throttle:30,1', 'permission:estado_resultados,ajustes'])->name('assets-destroy');
        });

    // Administración (prioridad 8): Usuarios y Roles y permisos — módulos propios,
    // fuera de /okr. Cada operación exige su permiso (ActionPermissionService) y,
    // si quien la hace no es admin, AccessDelegationGuard le impide otorgar más
    // de lo que su propio rol tiene. Alias /okr/responsibles/* en routes/okr.php.
    Route::prefix('usuarios')
        ->middleware('module:usuarios')
        ->name('usuarios.')
        ->controller(UserAdministrationController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('permission:usuarios,crear')->name('store');
            Route::post('/{user}/activar-acceso', 'enableAccess')->middleware('permission:usuarios,gestionar_acceso')->name('enable-access');
            Route::post('/{user}/revocar-acceso', 'disableAccess')->middleware('permission:usuarios,gestionar_acceso')->name('disable-access');
            Route::post('/{user}/bloqueo', 'toggleDisabled')->middleware('permission:usuarios,gestionar_acceso')->name('toggle-disabled');
            // Asignación masiva de contraseñas + descarga ÚNICA del Excel (Nombre, Usuario, Contraseña, Correo, Sucursal).
            Route::post('/contrasenas-masivas', 'bulkResetPasswords')->middleware(['throttle:10,1', 'permission:usuarios,restablecer'])->name('bulk-reset-passwords');
            Route::get('/contrasenas-masivas/descargar', 'downloadBulkPasswords')->middleware('permission:usuarios,restablecer')->name('bulk-passwords-download');
            Route::post('/{user}/restablecer-contrasena', 'resetPassword')->middleware(['throttle:10,1', 'permission:usuarios,restablecer'])->name('reset-password');
            Route::post('/{user}/reenviar-invitacion', 'resendWelcomeEmail')->middleware(['throttle:10,1', 'permission:usuarios,invitar'])->name('resend-invitation');
            Route::put('/{user}/rol', 'updateRole')->middleware('permission:usuarios,asignar_rol')->name('update-role');
            Route::put('/{user}/colaborador', 'linkEmployee')->middleware('permission:usuarios,editar')->name('link-employee');
            // Fase 6.4 — alcance por sucursal (mismo permiso que asignar rol: define qué datos ve).
            Route::put('/{user}/sucursales', 'updateBranchScope')->middleware('permission:usuarios,asignar_rol')->name('update-branch-scope');
            // Importación masiva del directorio de gerencias (solo administradores,
            // validado también en el controlador). Previsualizar → confirmar →
            // descargar el reporte de credenciales (una sola vez).
            Route::post('/importar/preview', 'importPreview')->middleware('permission:usuarios,crear')->name('import-preview');
            Route::post('/importar', 'importConfirm')->middleware('permission:usuarios,crear')->name('import');
            Route::get('/importar/credenciales', 'downloadImportCredentials')->middleware('permission:usuarios,crear')->name('import-credentials');
        });

    Route::prefix('roles')
        ->middleware('module:roles')
        ->name('roles.')
        ->controller(RoleAdministrationController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('permission:roles,crear')->name('store');
            Route::put('/{role}', 'update')->middleware('permission:roles,editar')->name('update');
            Route::delete('/{role}', 'destroy')->middleware('permission:roles,eliminar')->name('destroy');
        });
});

if (Features::enabled(Features::updatePasswords())) {
    // Espacio para lógica futura si la ocupas.
}

require __DIR__.'/settings.php';
