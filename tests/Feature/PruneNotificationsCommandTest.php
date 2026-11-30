<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Purga horaria de notificaciones (30-nov-2026): leídas > 7 días, no leídas > 30 días y
 * exceso sobre las 200 más recientes por usuario.
 */
function notificationRow(int $userId, string $created, ?string $read = null): array
{
    return [
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\Prueba',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id' => $userId,
        'data' => '{}',
        'read_at' => $read,
        'created_at' => $created,
        'updated_at' => $created,
    ];
}

it('borra leídas viejas y no leídas vencidas, conserva las recientes', function () {
    $keep = [
        notificationRow(1, now()->subDays(3)->toDateTimeString(), now()->subDays(2)->toDateTimeString()),
        notificationRow(1, now()->subDays(20)->toDateTimeString()),
    ];
    $drop = [
        notificationRow(1, now()->subDays(10)->toDateTimeString(), now()->subDays(8)->toDateTimeString()),
        notificationRow(1, now()->subDays(31)->toDateTimeString()),
    ];
    DB::table('notifications')->insert([...$keep, ...$drop]);

    $this->artisan('notificaciones:purgar')->assertSuccessful();

    expect(DB::table('notifications')->pluck('id')->sort()->values()->all())
        ->toBe(collect($keep)->pluck('id')->sort()->values()->all());
});

it('deja a cada usuario solo sus notificaciones más recientes', function () {
    config(['notifications.max_per_user' => 20]);
    $rows = [];
    foreach (range(1, 25) as $i) {
        $rows[] = notificationRow(7, now()->subMinutes($i)->toDateTimeString());
    }
    $rows[] = notificationRow(8, now()->subMinutes(30)->toDateTimeString());
    DB::table('notifications')->insert($rows);

    $this->artisan('notificaciones:purgar')->assertSuccessful();

    $remaining = DB::table('notifications')->where('notifiable_id', 7)->pluck('id')->all();
    expect($remaining)->toHaveCount(20)
        ->and($remaining)->toEqualCanonicalizing(collect($rows)->take(20)->pluck('id')->all())
        ->and(DB::table('notifications')->where('notifiable_id', 8)->count())->toBe(1);
});
