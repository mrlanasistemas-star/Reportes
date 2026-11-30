<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retención de notificaciones internas (campana)
    |--------------------------------------------------------------------------
    |
    | Las notificaciones son un aviso, no un registro (el historial vive en
    | cada módulo y en sus bitácoras), así que la tabla se mantiene chica.
    | El comando programado «notificaciones:purgar» borra cada hora:
    |
    | - las leídas con más de `read_retention_days` días;
    | - las no leídas con más de `unread_retention_days` días;
    | - por usuario, todo lo que pase de sus `max_per_user` más recientes.
    |
    */

    'read_retention_days' => max(1, (int) env('NOTIFICATIONS_READ_RETENTION_DAYS', 7)),

    'unread_retention_days' => max(1, (int) env('NOTIFICATIONS_UNREAD_RETENTION_DAYS', 30)),

    'max_per_user' => max(20, (int) env('NOTIFICATIONS_MAX_PER_USER', 200)),

];
