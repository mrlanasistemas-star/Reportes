<?php

use App\Models\User;
use App\Services\Pdf\BrowsershotPdfRenderer;
use App\Services\Pdf\PdfRenderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * Mesa de Control (/mesa-de-control): Reportes LEE la API v1 de Chat Manager
 * servidor a servidor (contrato chatManager/docs/mesa-de-control.md §7–§8). Aquí
 * se simula Chat Manager con Http::fake y el JSON de ejemplo con las cifras de
 * aceptación del requerimiento (equipo 666 / analista 98).
 */
const MC_URL = 'https://chatmanager.test/api/v1';
const MC_TOKEN = 'cm_live_pub123_supersecretvalue';

beforeEach(function () {
    $this->withoutVite();
    Mail::fake();
    Cache::flush();
    config([
        'services.chatmanager.url' => MC_URL,
        'services.chatmanager.token' => MC_TOKEN,
        'services.chatmanager.fake' => false,
    ]);
});

function mcFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/chatmanager/control-desk.json')), true);
}

function mcAdmin(): User
{
    return User::factory()->create(['role' => 'admin']);
}

/** Chat Manager simulado: cada endpoint responde con su parte del JSON de ejemplo. */
function mcFakeApi(): void
{
    $f = mcFixture();
    $page = fn (int $n) => array_map(fn ($i) => [
        'id' => $i, 'folio' => (string) $i, 'client' => 'CLIENTE '.$i, 'branch' => 'TULANCINGO', 'product' => 'CRECE', 'type' => 'Nueva',
        'analyst' => 'Beatriz López', 'status' => 'Completada', 'outcome' => 'approved', 'outcome_label' => 'Crédito aprobado', 'amount' => 12000.5,
        'received_at' => '2026-11-24T09:00:00-06:00', 'taken_at' => '2026-11-24T09:05:00-06:00', 'resolved_at' => '2026-11-24T09:30:00-06:00',
        'lead_minutes' => 30.0, 'queue_minutes' => 5.0, 'active_minutes' => null, 'reprocesses' => 0, 'url' => 'https://chatmanager.test/conversations/'.$i,
    ], range(1, $n));

    Http::fake([
        MC_URL.'/control-desk/team*' => Http::response(['data' => $f['team']], 200, ['X-Request-Id' => 'req-team']),
        MC_URL.'/control-desk/analysts/12*' => Http::response(['data' => $f['analysts']['12']], 200),
        MC_URL.'/control-desk/analysts/*' => Http::response(['message' => 'No encontrado', 'code' => 'not_found'], 404, ['X-Request-Id' => 'req-404']),
        MC_URL.'/control-desk/pareto*' => Http::response(['data' => $f['team']['pareto']], 200),
        MC_URL.'/control-desk/requests*' => Http::sequence()
            ->push(['data' => $page(3), 'meta' => ['next_cursor' => 'abc', 'prev_cursor' => null, 'limit' => 3]])
            ->push(['data' => $page(2), 'meta' => ['next_cursor' => null, 'prev_cursor' => 'xyz', 'limit' => 3]])
            ->whenEmpty(Http::response(['data' => [], 'meta' => ['next_cursor' => null, 'prev_cursor' => null, 'limit' => 25]])),
        MC_URL.'/control-desk/filters*' => Http::response(['data' => $f['filters']], 200),
    ]);
}

/** Usuario de un rol gerencial personalizado con los módulos/acciones dados. */
function mcUser($test, array $modules, array $actions = []): User
{
    $admin = mcAdmin();
    $name = 'Rol MC '.random_int(1000, 9999);
    $test->actingAs($admin)->post(route('roles.store'), [
        'name' => $name, 'description' => 'Prueba Mesa de Control', 'base_level' => 'gerencial', 'modules' => $modules, 'actions' => $actions,
    ])->assertSessionHasNoErrors();
    $key = DB::table('roles')->where('name', $name)->value('key');
    $email = 'mc'.random_int(1000, 9999).'@example.test';
    $test->actingAs($admin)->post(route('usuarios.store'), [
        'name' => $name, 'email' => $email, 'role' => $key, 'password_mode' => 'auto', 'send_invitation' => false, 'enable_access' => true, 'branch_scope' => 'all',
    ])->assertSessionHasNoErrors();

    return User::query()->where('email', $email)->firstOrFail();
}

it('renders the team page with the connection state and never exposes the token', function () {
    $response = $this->actingAs(mcAdmin())->get('/mesa-de-control?period=month&date=2026-11-15&branch=TULANCINGO&evil=1')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('MesaControl/Equipo')
            ->where('connection.configured', true)
            ->where('connection.sample', false)
            ->where('query', ['branch' => 'TULANCINGO', 'date' => '2026-11-15', 'period' => 'month'])
            ->where('can.export', true));

    expect($response->getContent())->not->toContain(MC_TOKEN)->not->toContain('chatmanager.test');
    Http::assertNothingSent();
});

it('renders a friendly not-configured state instead of an error', function () {
    config(['services.chatmanager.url' => null, 'services.chatmanager.token' => null]);
    Http::fake();
    $admin = mcAdmin();

    $this->actingAs($admin)->get('/mesa-de-control')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('MesaControl/Equipo')->where('connection.configured', false));
    $this->actingAs($admin)->get('/mesa-de-control/analistas/12')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('MesaControl/Analista')->where('analystId', 12)->where('connection.configured', false));

    $this->actingAs($admin)->getJson('/mesa-de-control/datos/equipo')
        ->assertStatus(503)
        ->assertJsonPath('code', 'not_configured')
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'CHATMANAGER_API_URL'));
    Http::assertNothingSent();
});

it('proxies the team board with the token and only whitelisted filters', function () {
    mcFakeApi();

    $response = $this->actingAs(mcAdmin())
        ->getJson('/mesa-de-control/datos/equipo?period=week&date=2026-11-24&analyst=12&outcome=approved&token=robado&url=http://evil&foo=bar&from=2026-01-01')
        ->assertOk()
        ->assertJsonPath('data.results.processed', 666)
        ->assertJsonPath('data.results.approved', 418)
        ->assertJsonPath('data.results.rejected', 183)
        ->assertJsonPath('data.results.cancelled', 65)
        ->assertJsonPath('data.goal.goal', 673)
        ->assertJsonPath('data.goal.gap', -7)
        ->assertJsonPath('data.results.net_hours.value', 272)
        ->assertJsonPath('data.capacity.analysts_in_goal', 4)
        ->assertJsonPath('data.pareto.cut_position', 6)
        ->assertJsonCount(7, 'data.analysts');

    expect(round($response->json('data.goal.compliance.value'), 2))->toBe(98.96)
        ->and(round($response->json('data.results.productivity.value'), 2))->toBe(2.45)
        ->and(round($response->json('data.results.minutes_per_request.value'), 2))->toBe(24.5)
        ->and($response->getContent())->not->toContain(MC_TOKEN);

    Http::assertSent(function (HttpRequest $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), MC_URL.'/control-desk/team')
            && $request->hasHeader('Authorization', 'Bearer '.MC_TOKEN)
            && $request->hasHeader('Accept', 'application/json')
            && $query === ['analyst' => '12', 'date' => '2026-11-24', 'outcome' => 'approved', 'period' => 'week'];
    });
});

it('proxies the analyst board, pareto and filters', function () {
    mcFakeApi();
    $admin = mcAdmin();

    $analyst = $this->actingAs($admin)->getJson('/mesa-de-control/datos/analistas/12?period=week&date=2026-11-24&analyst=99')
        ->assertOk()
        ->assertJsonPath('data.analyst.name', 'Beatriz López')
        ->assertJsonPath('data.results.processed', 98)
        ->assertJsonPath('data.results.approved', 61)
        ->assertJsonPath('data.results.rejected', 27)
        ->assertJsonPath('data.results.cancelled', 10)
        ->assertJsonPath('data.goal.goal', 99)
        ->assertJsonPath('data.goal.gap', -1)
        ->assertJsonCount(7, 'data.days');
    expect(round($analyst->json('data.goal.compliance.value'), 2))->toBe(98.99)
        ->and(round($analyst->json('data.results.productivity.value'), 2))->toBe(2.45)
        ->and(round($analyst->json('data.results.minutes_per_request.value'), 2))->toBe(24.49);

    // El analista va en la ruta: el filtro `analyst` de la URL no se reenvía al tablero individual.
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), MC_URL.'/control-desk/analysts/12') && ! str_contains($r->url(), 'analyst=99'));

    $this->actingAs($admin)->getJson('/mesa-de-control/datos/pareto?period=week')
        ->assertOk()
        ->assertJsonPath('data.cut_position', 6)
        ->assertJsonPath('data.group.value', 592)
        ->assertJsonPath('data.reading', fn ($r) => str_starts_with($r, '6 de 7 analistas'));

    $this->actingAs($admin)->getJson('/mesa-de-control/datos/filtros')
        ->assertOk()
        ->assertJsonCount(7, 'data.analysts')
        ->assertJsonPath('data.outcomes.0.value', 'approved')
        ->assertJsonPath('data.timezone', 'America/Mexico_City');
});

it('pages the requests behind a figure with the opaque cursor', function () {
    mcFakeApi();
    $admin = mcAdmin();

    $this->actingAs($admin)->getJson('/mesa-de-control/datos/solicitudes?period=week&metric=day:2026-11-24&limit=3')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.url', 'https://chatmanager.test/conversations/1')
        ->assertJsonPath('data.0.active_minutes', null)
        ->assertJsonPath('meta.next_cursor', 'abc')
        ->assertJsonPath('meta.prev_cursor', null);

    $this->actingAs($admin)->getJson('/mesa-de-control/datos/solicitudes?period=week&metric=day:2026-11-24&limit=3&cursor=abc')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.next_cursor', null)
        ->assertJsonPath('meta.prev_cursor', 'xyz');

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/control-desk/requests') && str_contains($r->url(), 'cursor=abc') && str_contains($r->url(), 'metric=day%3A2026-11-24'));
});

it('rejects invalid filters before calling Chat Manager', function (string $query, string $field) {
    Http::fake();

    $this->actingAs(mcAdmin())->getJson('/mesa-de-control/datos/'.$query)
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['message', 'errors' => [$field]]);

    Http::assertNothingSent();
})->with([
    'period' => ['equipo?period=year', 'period'],
    'date' => ['equipo?date=24/11/2026', 'date'],
    'range without dates' => ['equipo?period=range', 'from'],
    'range over 366 days' => ['equipo?period=range&from=2025-01-01&to=2026-06-30', 'to'],
    'outcome' => ['equipo?outcome=maybe', 'outcome'],
    'metric' => ['solicitudes?metric=drop table', 'metric'],
    'limit' => ['solicitudes?limit=500', 'limit'],
]);

it('maps Chat Manager errors to friendly messages, never a 500 page', function (int $upstream, int $expected, string $code, string $needle) {
    Http::fake([
        MC_URL.'/*' => Http::response(
            ['message' => 'upstream', 'code' => 'x', 'errors' => $upstream === 422 ? ['date' => ['La fecha no es válida.']] : null],
            $upstream,
            array_filter(['X-Request-Id' => 'req-'.$upstream, 'Retry-After' => $upstream === 429 ? '42' : null]),
        ),
    ]);

    $response = $this->actingAs(mcAdmin())->getJson('/mesa-de-control/datos/analistas/55?period=day')
        ->assertStatus($expected)
        ->assertJsonPath('code', $code)
        ->assertJsonPath('message', fn ($m) => str_contains($m, $needle));

    expect($response->getContent())->not->toContain(MC_TOKEN);
    if ($upstream === 429) {
        $response->assertHeader('Retry-After', '42')->assertJsonPath('retry_after', 42);
    }
    if ($upstream === 500) {
        $response->assertJsonPath('request_id', 'req-500');
    }
})->with([
    '401' => [401, 502, 'unauthenticated', 'inválido o ya venció'],
    '403' => [403, 502, 'forbidden', 'control-desk:read'],
    '404' => [404, 404, 'not_found', 'analista no existe'],
    '422' => [422, 422, 'validation_failed', 'La fecha no es válida'],
    '429' => [429, 429, 'rate_limited', '42 s'],
    '500' => [500, 502, 'server_error', 'folio req-500'],
]);

it('reports when Chat Manager does not respond', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect with '.MC_TOKEN));

    $response = $this->actingAs(mcAdmin())->getJson('/mesa-de-control/datos/equipo')
        ->assertStatus(504)
        ->assertJsonPath('code', 'unreachable')
        ->assertJsonPath('message', 'Chat Manager no responde. Intenta de nuevo en unos minutos.');

    expect($response->getContent())->not->toContain(MC_TOKEN);
});

it('caches successful boards briefly and never caches errors', function () {
    Http::fake([
        MC_URL.'/control-desk/team*' => Http::sequence()
            ->push(['message' => 'boom', 'code' => 'server_error'], 500)
            ->push(['data' => mcFixture()['team']], 200),
    ]);
    $admin = mcAdmin();

    $this->actingAs($admin)->getJson('/mesa-de-control/datos/equipo?period=week')->assertStatus(502);
    $this->actingAs($admin)->getJson('/mesa-de-control/datos/equipo?period=week')->assertOk()->assertJsonPath('data.results.processed', 666);
    $this->actingAs($admin)->getJson('/mesa-de-control/datos/equipo?period=week')->assertOk()->assertJsonPath('data.results.processed', 666);

    Http::assertSentCount(2);
});

it('requires the mesa_control module and the exportar action', function () {
    Http::fake();
    $without = mcUser($this, ['okr']);
    $this->actingAs($without)->get('/mesa-de-control')->assertForbidden();
    $this->actingAs($without)->getJson('/mesa-de-control/datos/equipo')->assertForbidden();

    $viewer = mcUser($this, ['mesa_control']);
    $this->actingAs($viewer)->get('/mesa-de-control')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.export', false));
    $this->actingAs($viewer)->get('/mesa-de-control/exportar/excel')->assertForbidden();

    $exporter = mcUser($this, ['mesa_control'], ['mesa_control' => ['exportar']]);
    $this->actingAs($exporter)->get('/mesa-de-control')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.export', true));
    expect(collect($this->actingAs($exporter)->get('/mesa-de-control')->viewData('page')['props']['auth']['modules'] ?? []))->toContain('mesa_control');
});

it('exports the team board to Excel with comparison, days, pareto and processed requests', function () {
    mcFakeApi();

    $response = $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/excel?period=week&date=2026-11-24')->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('mesa-de-control_gerencia_2026-11-23-2026-11-29.xlsx');

    $book = IOFactory::load($response->getFile()->getPathname());
    expect($book->getSheetNames())->toBe(['Resumen', 'Comparativo analistas', 'Detalle diario', 'Pareto', 'Solicitudes procesadas', 'Hallazgos']);

    $comparison = $book->getSheetByName('Comparativo analistas');
    expect($comparison->getCell('A2')->getValue())->toBe('Ana Martínez')
        ->and($comparison->getCell('B2')->getValue())->toBe(112)
        ->and($comparison->getCell('A9')->getValue())->toBe('EQUIPO')
        ->and($comparison->getCell('B9')->getValue())->toBe(666)
        ->and($comparison->getCell('C9')->getValue())->toBe(673);

    // Las dos páginas del detalle (3 + 2 solicitudes) se juntan en la hoja.
    $requests = $book->getSheetByName('Solicitudes procesadas');
    expect($requests->getCell('A6')->getValue())->not->toBeNull()
        ->and($requests->getCell('O2')->getValue())->toBe('No disponible');
});

it('exports one analyst board when asked', function () {
    mcFakeApi();

    $response = $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/excel?period=week&board_analyst=12')->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());

    expect($book->getSheetNames())->toBe(['Resumen', 'Detalle diario', 'Solicitudes procesadas', 'Hallazgos'])
        ->and($book->getSheetByName('Detalle diario')->getCell('C2')->getValue())->toBe(22);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/control-desk/requests') && str_contains($r->url(), 'analyst=12'));
});

it('answers export errors as JSON so the download shows a message', function () {
    Http::fake([MC_URL.'/*' => Http::response(['message' => 'x', 'code' => 'unauthenticated'], 401)]);

    $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/excel?period=week')
        ->assertStatus(502)
        ->assertJsonPath('code', 'unauthenticated');
});

it('serves the sample data locally with CHATMANAGER_FAKE and ignores it in production', function () {
    Http::fake();
    config(['services.chatmanager.url' => null, 'services.chatmanager.token' => null, 'services.chatmanager.fake' => true]);
    $admin = mcAdmin();

    $this->actingAs($admin)->get('/mesa-de-control')
        ->assertInertia(fn (Assert $page) => $page->where('connection.configured', true)->where('connection.sample', true));
    $this->actingAs($admin)->getJson('/mesa-de-control/datos/equipo')->assertOk()->assertJsonPath('data.results.processed', 666);
    $this->actingAs($admin)->getJson('/mesa-de-control/datos/analistas/15')->assertOk()
        ->assertJsonPath('data.analyst.name', 'Elena Cruz')
        ->assertJsonPath('data.results.processed', 74)
        ->assertJsonPath('data.goal.goal', 99);
    $page = $this->actingAs($admin)->getJson('/mesa-de-control/datos/solicitudes?metric=approved&limit=100')->assertOk();
    expect($page->json('meta.next_cursor'))->not->toBeNull();
    Http::assertNothingSent();

    app()->detectEnvironment(fn () => 'production');
    $this->actingAs($admin)->getJson('/mesa-de-control/datos/equipo')->assertStatus(503)->assertJsonPath('code', 'not_configured');
});

it('grants the module by default only to dirección comercial roles', function () {
    $now = now();
    DB::table('roles')->insert([
        ['key' => 'dir_com', 'name' => 'Dirección Comercial', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'gte_suc', 'name' => 'Gerente de Sucursal', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
    ]);

    $migration = require database_path('migrations/2026_11_30_000401_add_mesa_control_module_permissions.php');
    $migration->up();
    $migration->up(); // idempotente

    $modules = DB::table('role_module_access')->where('module', 'mesa_control')->pluck('role')->all();
    $actions = DB::table('role_action_permissions')->where('module', 'mesa_control')->get(['role', 'action'])->map(fn ($r) => "{$r->role}:{$r->action}")->all();

    expect($modules)->toBe(['dir_com'])->and($actions)->toBe(['dir_com:exportar']);
});

// ── Tablero de una página (PDF carta horizontal / PNG) ────────────────────────

/**
 * Sustituye Chrome: guarda el HTML que se imprimiría y escribe un archivo falso.
 */
function mcFakeRenderer(): object
{
    $captured = (object) ['html' => null, 'options' => [], 'image' => false];
    $renderer = Mockery::mock(BrowsershotPdfRenderer::class);
    $renderer->shouldReceive('renderHtmlToFile')->andReturnUsing(function (string $html, string $path, array $options) use ($captured) {
        $captured->html = $html;
        $captured->options = $options;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, '%PDF-1.7 fake');
    });
    $renderer->shouldReceive('renderHtmlToImage')->andReturnUsing(function (string $html, string $path, array $options) use ($captured) {
        $captured->html = $html;
        $captured->options = $options;
        $captured->image = true;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, "\x89PNG fake");
    });
    app()->instance(BrowsershotPdfRenderer::class, $renderer);

    return $captured;
}

it('downloads the team sheet as a one-page landscape Letter PDF with folio, figures and signatures', function () {
    mcFakeApi();
    $captured = mcFakeRenderer();

    $response = $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/tablero/equipo/pdf?period=week&date=2026-11-24')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('content-disposition'))->toContain('tablero-gerencial-semana-48-2026.pdf');

    expect($captured->options)->toMatchArray(['format' => 'Letter', 'landscape' => true, 'full_bleed' => true, 'scale' => 0.66, 'pages' => '1', 'window' => [1600, 1236]])
        ->and($captured->html)->toContain('TABLERO GERENCIAL')
        ->toContain('SEMANA 48 · 23-27 NOV 2026')
        ->toContain('>666<')
        ->toContain('98.96%')
        ->toContain('2.45 sol/h')
        ->toContain('24.50 min/sol.')
        ->toContain('BRECHA −7 SOLICITUDES')
        ->toContain('4 de 7')
        ->toContain('COMPARATIVA ENTRE ANALISTAS')
        ->toContain('Ana Martínez')
        ->toContain('stroke-dasharray="6 4"')
        ->toContain('HALLAZGOS')
        ->toContain('PLAN DE ACCIÓN')
        ->toContain('Redistribuir la carga')
        ->toContain('Gerencia de Mesa de Control · 04/12/2026')
        ->toContain('Gerente de Mesa de Control')
        ->toContain('Dirección Comercial / General')
        ->toContain('Folio <b>MC-EQ-20261123-20261129</b>')
        ->toContain('Emitido ')
        ->toContain('data:image/png;base64,')
        ->not->toContain('chatmanager.test')
        ->not->toContain(MC_TOKEN);
});

it('downloads the analyst sheet with the individual acceptance figures and both signatures', function () {
    mcFakeApi();
    $captured = mcFakeRenderer();

    $response = $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/tablero/analistas/12/pdf?period=week&date=2026-11-24')->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('tablero-individual-beatriz-lopez-semana-48-2026.pdf');

    expect($captured->html)->toContain('TABLERO INDIVIDUAL')
        ->toContain('BEATRIZ LÓPEZ')
        ->toContain('>98<')
        ->toContain('61 + 27 + 10')
        ->toContain('62.2% del total')
        ->toContain('$719,200')
        ->toContain('2.45 sol/h')
        ->toContain('24.49 min/sol.')
        ->toContain('98.99%')
        ->toContain('BRECHA −1 SOLICITUD')
        ->toContain('de 99 solicitudes')
        ->toContain('DETALLE DIARIO · SEMANA 48')
        ->toContain('P90 Lead Time')
        ->toContain('48 min')
        ->toContain('Analista de Mesa de Control')
        ->toContain('Gerente de Mesa de Control')
        ->toContain('Folio <b>MC-A12-20261123-20261129</b>');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/control-desk/analysts/12'));
});

it('captures the Pareto sheet as PNG and previews a sheet as HTML without folio', function () {
    mcFakeApi();
    $captured = mcFakeRenderer();
    $admin = mcAdmin();

    $response = $this->actingAs($admin)->get('/mesa-de-control/exportar/tablero/pareto/png?period=week&date=2026-11-24')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
    expect($response->headers->get('content-disposition'))->toContain('pareto-solicitudes-semana-48-2026.png')
        ->and($captured->image)->toBeTrue()
        ->and($captured->options)->toMatchArray(['width' => 1600, 'height' => 1236, 'scale' => 2])
        ->and($captured->html)->toContain('DIAGRAMA DE PARETO')->toContain('DETALLE POR ANALISTA')->toContain('concentran')
        ->toContain('Folio <b>MC-PARETO-20261123-20261129</b>');

    $preview = $this->actingAs($admin)->get('/mesa-de-control/exportar/tablero/equipo/html?period=week&date=2026-11-24')->assertOk();
    expect($preview->headers->get('content-security-policy'))->toContain("default-src 'none'")
        ->and($preview->getContent())->toContain('Vista previa')->toContain('98.96%')->not->toContain('Folio <b>');
});

it('prints missing metrics as «No aplica» / «No disponible», never as zero', function () {
    $board = mcFixture()['analysts']['12'];
    $board['results']['productivity'] = ['value' => null, 'reason' => 'not_available'];
    $board['results']['minutes_per_request'] = ['value' => null, 'reason' => 'not_available'];
    $board['results']['average_ticket'] = ['value' => null, 'reason' => 'not_applicable'];
    $board['quality']['fpy'] = ['value' => null, 'reason' => 'not_applicable'];
    unset($board['times']['lead_time_p90']);
    Http::fake([MC_URL.'/control-desk/analysts/12*' => Http::response(['data' => $board], 200)]);
    $captured = mcFakeRenderer();

    $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/tablero/analistas/12/pdf?period=week&date=2026-11-24')->assertOk();

    expect($captured->html)->toContain('No disponible')
        ->toContain('No aplica')
        ->toContain('Min/sol. no disponible')
        ->not->toContain('0.00 sol/h')
        ->not->toContain('$0<');
});

it('guards the sheets with the exportar action and explains render or upstream failures in Spanish', function () {
    mcFakeApi();
    $viewer = mcUser($this, ['mesa_control']);
    $this->actingAs($viewer)->get('/mesa-de-control/exportar/tablero/equipo/pdf')->assertForbidden();
    $this->actingAs($viewer)->get('/mesa-de-control/exportar/tablero/analistas/12/png')->assertForbidden();
    $this->actingAs($viewer)->get('/mesa-de-control/exportar/tablero/pareto/html')->assertForbidden();
    $this->actingAs(mcAdmin())->get('/mesa-de-control/exportar/tablero/equipo/docx')->assertNotFound();

    $renderer = Mockery::mock(BrowsershotPdfRenderer::class);
    $renderer->shouldReceive('renderHtmlToFile')->andThrow(PdfRenderException::chromeNotFound());
    app()->instance(BrowsershotPdfRenderer::class, $renderer);

    $this->actingAs(mcAdmin())->getJson('/mesa-de-control/exportar/tablero/equipo/pdf?period=week')
        ->assertStatus(503)
        ->assertJsonPath('code', 'sheet_render_failed')
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'No se pudo generar el PDF del tablero'));

    $this->actingAs(mcAdmin())->getJson('/mesa-de-control/exportar/tablero/analistas/99/pdf?period=week')
        ->assertStatus(404)
        ->assertJsonPath('code', 'not_found');
});
