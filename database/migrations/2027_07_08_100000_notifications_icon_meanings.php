<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Значки по смыслу (14.12.2026, `App\Support\Icon`): лента уведомлений хранит значок в `data.icon` — у прежних записей там имя
 * рисунка («bell», «fire», «user»). Переводим в смыслы, иначе старые строки ленты остались бы без значка.
 */
return new class extends Migration
{
    private const MAP = [
        'layers' => 'state', 'building' => 'company', 'award' => 'reward', 'gauge' => 'mileage', 'tag' => 'price',
        'hourglass' => 'duration', 'calendar-plus' => 'date-added', 'parking' => 'park', 'barcode' => 'vin', 'zap' => 'urgent',
        'sparkles' => 'recognize', 'ban' => 'blocked', 'trending-down' => 'price-drop', 'thumbs-up' => 'approve',
        'warehouse' => 'garage', 'hand-coins' => 'fee', 'truck' => 'logistics', 'car-front' => 'car', 'clock' => 'wait',
        'clock-hands' => 'wait', 'calendar' => 'date', 'timer' => 'deadline', 'bell' => 'notifications', 'user' => 'person',
        'grid' => 'view-grid', 'sun' => 'theme-light', 'moon' => 'theme-dark', 'x' => 'close', 'plus' => 'add',
        'chevron-right' => 'next', 'chevron-left' => 'back', 'chevron-down' => 'unfold', 'check' => 'done',
        'faceid' => 'passkey', 'key' => 'password', 'trash' => 'delete', 'grip' => 'drag', 'file' => 'document',
        'chain' => 'relations', 'check-check' => 'read-all', 'map-pin' => 'place', 'users' => 'people',
        'check-circle' => 'done-circle', 'columns' => 'view-wide', 'refresh' => 'retry', 'clip' => 'attach', 'flag' => 'label',
        'smartphone' => 'mobile', 'bookmark' => 'favorite', 'exit' => 'logout', 'login' => 'login-as', 'arrow-up' => 'asc',
        'list' => 'view-list', 'grid-2' => 'view-grid', 'shelves' => 'view-shelves', 'table' => 'view-table',
        'expand' => 'fullscreen', 'arrow-down' => 'desc', 'eye' => 'show', 'eye-off' => 'hide', 'mail-forward' => 'forward',
        'mail-reply' => 'reply', 'fire' => 'urgent', 'bag' => 'sale', 'req-intake' => 'intake', 'req-release' => 'release',
        'req-inspect' => 'inspect', 'cart' => 'purchase', 'siren' => 'alert',
    ];

    public function up(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::update("update notifications set data = jsonb_set(data, '{icon}', to_jsonb(?::text)) where data->>'icon' = ?", [$new, $old]);
        }
    }

    /** Откат выпуска: смысл — снова прежним именем рисунка (у нескольких прежних один смысл — первым из списка). */
    public function down(): void
    {
        foreach (array_flip(array_reverse(self::MAP, true)) as $new => $old) {
            DB::update("update notifications set data = jsonb_set(data, '{icon}', to_jsonb(?::text)) where data->>'icon' = ?", [$old, $new]);
        }
    }
};
