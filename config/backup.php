<?php

return [

    // Used-disk percentage at which bot:ops-alerts pages the install's owner. The alert exists
    // because a full disk is not a degraded service here: Redis stops accepting writes and every
    // bot goes silent while every container still reports healthy.
    'disk_warn_percent' => (float) env('PLATFORM_DISK_WARN_PERCENT', 85),

    // Directory (under storage/app) where durable backup copies are kept. This lives on the
    // persisted app_storage volume, so backups survive container restarts.
    'dir' => env('BACKUP_DIR', 'backups'),

    // How many backups to retain per kind (full dumps / pre-restore snapshots).
    'retain' => (int) env('BACKUP_RETAIN', 14),

    // Optional at-rest encryption. Set a passphrase to encrypt every stored/sent backup
    // (sodium secretstream). Empty = no encryption. Restore auto-detects & decrypts with this.
    'passphrase' => env('BACKUP_PASSPHRASE', ''),

    // Telegram bots can't send documents larger than 50MB — above this (MB) we keep the file
    // in durable storage and notify the admin instead of failing silently.
    'telegram_max_mb' => (int) env('BACKUP_TELEGRAM_MAX_MB', 45),

    /*
    | «📦 خروجی کامل اطلاعات» (ShopExportJob). One ZIP part is kept under `part_bytes` so it fits a bot
    | upload (Telegram's cap is 50 MB); a bigger export is sent as several parts. `file_bytes` is where
    | one section's JSON/CSV rolls over into a second file — 0 means 90% of a part, which guarantees a
    | file always fits a part on its own.
    */
    'shop_export' => [
        'part_bytes' => (int) env('SHOP_EXPORT_PART_BYTES', 45 * 1024 * 1024),
        'file_bytes' => (int) env('SHOP_EXPORT_FILE_BYTES', 0),
    ],

    /*
    | Where an off-server copy is delivered. These MUST live here rather than being read with
    | env() at the call site: the production entrypoint runs `php artisan config:cache`, after
    | which env() returns null everywhere outside config files. Read directly, the backup command
    | therefore found no token in production, skipped delivery, and logged "not configured" about
    | variables that were configured perfectly well — so the only copy of the database stayed on
    | the same server it was protecting against losing.
    |
    | SECURITY: the dump contains the shop's data and the admin password hashes, so this may
    | only ever be a bot and chat that belong to the install's owner — never the shop's customer-facing bot.
    */
    'bot_token' => env('BACKUP_BOT_TOKEN'),
    'chat_id' => env('BACKUP_CHAT_ID'),

];
