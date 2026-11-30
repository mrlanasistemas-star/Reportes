<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comando `notificaciones:purgar` — mantiene chica la tabla `notifications` (30-nov-2026).
 *
 * Borra las notificaciones leídas viejas, las no leídas que nadie abrió y, por usuario, lo que
 * pase de sus más recientes (config/notifications.php). Misma regla que Chat Manager. Borra por
 * lotes de ids (portable MySQL/MariaDB/SQLite, sin un DELETE masivo que bloquee la tabla).
 *
 * Cuándo usarlo: lo ejecuta el scheduler cada hora.
 * Escribe en BD: SÍ (borra filas de `notifications`).
 *
 * Ejemplos:
 *   php artisan notificaciones:purgar
 */
class PruneNotificationsCommand extends Command
{
    private const BATCH = 1000;

    protected $signature = 'notificaciones:purgar';

    protected $description = 'Borra notificaciones leídas viejas, no leídas vencidas y el exceso por usuario.';

    public function handle(): int
    {
        if (! Schema::hasTable('notifications')) {
            $this->info('No existe la tabla de notificaciones: nada que purgar.');

            return self::SUCCESS;
        }

        $readDays = max(1, (int) config('notifications.read_retention_days', 7));
        $unreadDays = max(1, (int) config('notifications.unread_retention_days', 30));
        $keep = max(20, (int) config('notifications.max_per_user', 200));

        $expired = $this->deleteInBatches(fn () => DB::table('notifications')
            ->where(fn ($q) => $q
                ->where(fn ($read) => $read->whereNotNull('read_at')->where('read_at', '<', now()->subDays($readDays)))
                ->orWhere(fn ($old) => $old->whereNull('read_at')->where('created_at', '<', now()->subDays($unreadDays)))));

        $trimmed = $this->trimPerUser($keep);

        $this->info("Notificaciones borradas: {$expired} vencidas y {$trimmed} por exceder {$keep} por usuario.");

        return self::SUCCESS;
    }

    /** Por usuario, borra todo lo que quede después de sus `$keep` notificaciones más recientes. */
    private function trimPerUser(int $keep): int
    {
        $deleted = 0;

        $crowded = DB::table('notifications')
            ->select(['notifiable_type', 'notifiable_id'])
            ->groupBy('notifiable_type', 'notifiable_id')
            ->havingRaw('COUNT(*) > ?', [$keep])
            ->get();

        foreach ($crowded as $owner) {
            $keepIds = DB::table('notifications')
                ->where('notifiable_type', $owner->notifiable_type)
                ->where('notifiable_id', $owner->notifiable_id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($keep)
                ->pluck('id')
                ->all();

            $deleted += $this->deleteInBatches(fn () => DB::table('notifications')
                ->where('notifiable_type', $owner->notifiable_type)
                ->where('notifiable_id', $owner->notifiable_id)
                ->whereNotIn('id', $keepIds));
        }

        return $deleted;
    }

    /**
     * @param  callable(): Builder  $query
     */
    private function deleteInBatches(callable $query): int
    {
        $total = 0;

        do {
            $ids = $query()->limit(self::BATCH)->pluck('id')->all();

            if ($ids === []) {
                break;
            }

            $total += DB::table('notifications')->whereIn('id', $ids)->delete();
        } while (count($ids) === self::BATCH);

        return $total;
    }
}
