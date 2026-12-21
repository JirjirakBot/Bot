<?php

namespace App\Services\ShopExport;

/**
 * The audit behind the export: every table and every column, and what became of it.
 *
 * ExportSchema says what the seller GETS. This says where each piece comes FROM, and — the part that
 * matters the day somebody adds a migration — why everything else was left behind. ShopExportCoverageTest
 * reads the migrated schema and fails on any table that is in neither TABLES nor EXCLUDED_TABLES, and
 * on any column of an exported table that is in neither its `exported` nor its `excluded` list. A new
 * column therefore cannot slip into the export by default (the allow-list in ExportSchema still
 * governs that) and cannot slip OUT of it unnoticed either: somebody has to decide, and write down why.
 *
 * `exported` means the column's information reaches the file — as itself, or resolved to the public
 * handle a person can use (a bot user id becomes a Telegram id, an order id a tracking code, a plan id
 * a plan ref). JSON columns that are exported in part name the keys that are taken in `partial`.
 */
final class ExportCoverage
{
    private const ROW_ID = 'internal row id — records point at each other by public handles and refs';

    private const SHOP = 'the shop itself (the export is one shop)';

    private const TOUCHED = 'row bookkeeping, not a business event';

    private const CATALOG_STAMP = 'when a catalogue row was typed in, not a business event';

    /**
     * Tables whose rows are not a shop's business data, or are nothing but secrets.
     *
     * @var array<string,string>
     */
    public const EXCLUDED_TABLES = [
        'cache' => 'framework cache',
        'cache_locks' => 'framework locks',
        'failed_jobs' => 'queue internals (and encrypted payloads)',
        'job_batches' => 'queue internals',
        'jobs' => 'queue internals',
        'migrations' => 'schema history',
        'polls' => 'a poll row is a pointer to one Telegram message in a chat of THIS bot (and the tally Telegram reports for it); another install\'s bot cannot stop it or receive its votes, so the row would be a result that never moves again',
        // F10 «🏅 مأموریت‌ها» — one contiguous block.
        'referral_alerts' => 'review notes about suspicious referral links; derived from the referral tree, which is exported, and meaningful only to the seller who reviewed them here',
        'journey_events' => 'derived funnel telemetry (one row per customer per step per day), rebuilt by use; carries ids only and nothing a shop needs to move',
        'panel_leftovers' => 'housekeeping about THIS server\'s panel calls — users a panel refused to delete; panel ids and refusals mean nothing on another install',
        'password_reset_tokens' => 'operator credentials',
        'sessions' => 'login sessions — credentials',
        'users' => 'operator (Filament) accounts, not a shop\'s',
        'platform_settings' => 'install-wide configuration and keys, owned by no shop',
        'bot_message_expiries' => 'scheduler for deleting sent payment messages; chat/message ids only',
        'abandoned_checkouts' => 'reminder bookkeeping: how many nudges went out for one unpaid invoice and whether it was later paid — rebuilt by the next sweep, and the orders themselves are exported',
        'customer_segments' => 'saved audience rules name this install\'s category and plan ids, which do not survive a move; the audiences are rebuilt in a minute from «👥 مخاطب‌ها»',
        'join_gift_claims' => 'the once-per-customer ledger of the membership gift; the wallet credit or discount code each claim produced is already in the wallet and discount-code sections',
        // «📊 آمار کانال» (support-account channel statistics) — one contiguous block.
        // «support-account outreach» (shared gate) — one contiguous block.
        'reseller_levels' => 'a handful of typed price-list rows («💲 سطح‌های قیمت نمایندگی»), made again in a minute — not carried by the export yet',
        'direct_messages' => 'the anchor of a «🎫 پاسخ / تیکت» button under an admin\'s DM; a DM that was answered lives on in the ticket it opened, which is exported',
        'reseller_applications' => 'a reseller application\'s file: its answers are the first message of its ticket and its conversation is that ticket, both exported; the decision is in the resellers section and the audit trail',
        'reseller_application_questions' => 'the handful of questions on «📝 فرم درخواست نمایندگی», reworded in a minute — not carried by the export yet',
        'topup_tiers' => 'a shop\'s volume/day price brackets («🪜 قیمت پلکانی»): retyped in a minute — not carried by the export yet, so a moved shop starts on the flat per-GB/per-day price until they are added again',
    ];

    /**
     * @var array<string, array{sections:list<string>, exported:list<string>, excluded:array<string,string>, partial?:array<string,list<string>>}>
     */
    public const TABLES = [
        'tenants' => [
            'sections' => ['settings', 'manifest'],
            'exported' => ['name', 'bot_username', 'currency', 'locale', 'branding', 'switches', 'payment_config',
                'type', 'status', 'created_at'],
            'partial' => ['payment_config' => ['card.cards[].number', 'card.cards[].holder', 'card.cards[].group_id', 'card.cards[].section', 'card.cards[].active']],
            'excluded' => [
                'id' => self::ROW_ID,
                'parent_tenant_id' => 'a reseller bot says so as manifest shop.kind; the parent is not its to name',
                'slug' => 'internal handle',
                'bot_token' => 'SECRET',
                'webhook_secret' => 'SECRET',
                'webhook_secret_hash' => 'SECRET — blind index of the webhook secret',
                'feature_flags' => 'internal feature flags, not the shop\'s settings',
                'suspended_by' => 'reseller-bot lifecycle state',
                'reseller_id' => self::ROW_ID,
                'reseller_paused_at' => 'reseller-bot lifecycle state',
                'admin_disabled_at' => 'reseller-bot lifecycle state',
                'removed_at' => 'reseller-bot lifecycle state',
                'username_seq' => 'internal counter for generated service usernames',
                'updated_at' => self::TOUCHED,
            ],
        ],
        'bot_users' => [
            'sections' => ['customers', 'referrals'],
            'exported' => ['telegram_id', 'username', 'first_name', 'language', 'role', 'wallet_balance', 'referrer_id',
                'is_banned', 'meta', 'created_at', 'phone', 'group_id', 'attributed_at',
                'last_lottery_spin_at', 'is_trusted', 'rules_accepted_version', 'rules_accepted_at',
                'blocked_bot_at'],
            'partial' => ['meta' => ['admin_note']],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'updated_at' => self::TOUCHED,
                'phone_verified_at' => 'stats bookkeeping of «📱 احراز شماره» — the number itself is exported',
                'last_broadcast_at' => 'broadcast frequency-cap bookkeeping',
            ],
        ],
        'accounts' => [
            'sections' => ['services'],
            'exported' => ['order_id', 'bot_user_id', 'panel_id', 'external_id', 'subscription_url', 'data_limit_gb',
                'used_traffic_bytes', 'expires_at', 'status', 'last_sync_at', 'meta', 'created_at', 'last_connect_at',
                'ip_limit', 'location_id', 'starts_on_first_use', 'hold_days', 'metered_billed_bytes', 'metered_spent',
                'metered_suspended', 'metered_ceiling_bytes', 'location_refs', 'delivered_at'],
            'partial' => ['meta' => ['label', 'note', 'auto_renew', 'paused_at', 'trial']],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'configs' => 'VPN credentials of each service — regenerable from the panel; the subscription link is exported',
                'configs_gz' => 'compressed copy of configs',
                'sub_token' => 'SECRET — the token behind the bot-hosted subscription URL',
                'updated_at' => self::TOUCHED,
                'trial_nudged_at' => 'internal stamp of the trial follow-up message',
                'usage_digest_month' => 'internal stamp of the monthly usage digest',
                'missing_since' => 'panel-sync health bookkeeping',
                'missing_strikes' => 'panel-sync health bookkeeping',
                'plan_id' => 'internal row id of the plan the service is on now; the export names the plan it was sold on (`plan`, `plan_ref`), as before',
            ],
        ],
        'orders' => [
            'sections' => ['orders'],
            'exported' => ['bot_user_id', 'plan_id', 'reseller_id', 'type', 'status', 'amount', 'currency', 'discount_code',
                'meta', 'created_at', 'updated_at', 'tracking_number', 'refunded_at', 'vat_percent', 'vat_amount', 'source'],
            'partial' => ['meta' => ['wallet_topup', 'reseller_buy', 'trial', 'gift_code_id', 'custom_name', 'reseller_charged',
                'reseller_cost', 'base_amount', 'cashback_amount', 'account_id', 'location_id', 'quantity', 'add_gb',
                'custom_gb', 'add_days', 'custom_days', 'add_users', 'bonus_gb', 'bonus_days',
                'recipient', 'answers', 'imported']],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP],
        ],
        'payments' => [
            'sections' => ['payments'],
            'exported' => ['order_id', 'rail', 'provider', 'amount', 'currency', 'status', 'external_ref', 'receipt_path',
                'confirmed_at', 'created_at', 'tracking_number', 'expected_amount', 'auto_score', 'auto_decision',
                'auto_decided_at', 'fee_amount', 'net_amount', 'foreign_amount', 'foreign_currency', 'fx_rate', 'surcharge_amount', 'txid'],
            'partial' => ['receipt_path' => ['only whether one exists (has_receipt)'], 'external_ref' => ['not for card payments, where it is a Telegram file handle']],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'receipt_hash' => 'duplicate-receipt fingerprint',
                'payload' => 'raw gateway / Telegram payload: file handles and gateway tokens',
                'auto_signals' => 'auto-approve diagnostics',
                'receipt_delivered_at' => 'notification bookkeeping',
                'last_verified_at' => 'gateway re-check bookkeeping',
                'receipt_retried_at' => 'notification bookkeeping',
                'updated_at' => self::TOUCHED,
            ],
        ],
        'wallet_transactions' => [
            'sections' => ['wallet_transactions', 'referral_rewards'],
            'exported' => ['bot_user_id', 'amount', 'type', 'balance_after', 'reference_type', 'reference_id', 'description',
                'meta', 'created_at', 'tracking_number'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'manual_configs' => [
            'sections' => ['manual_configs', 'replacement_requests'],
            'exported' => ['plan_id', 'config', 'order_id', 'sold_at', 'created_at', 'title', 'note', 'expires_on', 'file_name', 'replaced_at'],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'file_id' => 'a Telegram file handle only this bot can download',
                'updated_at' => self::TOUCHED,
            ],
        ],
        'refund_requests' => [
            'sections' => ['refund_requests'],
            'exported' => ['bot_user_id', 'order_id', 'account_id', 'status', 'reason', 'amount', 'partial', 'note', 'decided_by', 'decided_at', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'replacement_requests' => [
            'sections' => ['replacement_requests'],
            'exported' => ['bot_user_id', 'account_id', 'manual_config_id', 'status', 'reason', 'note', 'decided_by', 'decided_at', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'discount_codes' => [
            'sections' => ['discount_codes', 'discount_redemptions'],
            'exported' => ['code', 'type', 'value', 'max_uses', 'used_count', 'min_amount', 'plan_id', 'expires_at', 'is_active',
                'created_at', 'per_user_limit', 'max_discount', 'first_purchase_only', 'applies_to', 'product_kind', 'group_id', 'campaign_name',
                'starts_at', 'campaign_message', 'announced_at', 'panel_ids', 'repeat_days', 'repeat_parent_id', 'owner_telegram_id',
                'auto_source', 'archived_at'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED,
                'live_code' => 'computed by the database from code and archived_at, both exported'],
        ],
        'discount_code_redemptions' => [
            'sections' => ['discount_redemptions'],
            'exported' => ['discount_code_id', 'bot_user_id', 'order_id', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'updated_at' => self::TOUCHED],
        ],
        'gift_codes' => [
            'sections' => ['gift_codes', 'gift_redemptions'],
            'exported' => ['code', 'amount', 'max_uses', 'used_count', 'expires_at', 'is_active', 'created_at', 'kind', 'plan_id', 'quantity'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'gift_code_redemptions' => [
            'sections' => ['gift_redemptions'],
            'exported' => ['gift_code_id', 'bot_user_id', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'updated_at' => self::TOUCHED],
        ],
        'payment_cashback_rules' => [
            'sections' => ['cashback_rules'],
            'exported' => ['name', 'rail', 'min_amount', 'reward_type', 'reward_value', 'max_reward', 'starts_at', 'ends_at',
                'is_active', 'created_at', 'applies_to'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'payment_cashback_redemptions' => [
            'sections' => ['cashback_rewards'],
            'exported' => ['rule_id', 'payment_id', 'order_id', 'bot_user_id', 'reward_amount', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'tickets' => [
            'sections' => ['tickets'],
            'exported' => ['bot_user_id', 'subject', 'category', 'status', 'assigned_to', 'last_message_at', 'archived_at', 'created_at', 'meta', 'account_id'],
            'partial' => ['meta' => ['assigned_at']],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED,
                // Support-account post-ticket survey (SupportSurvey): the export schema has no rating field yet.
                'rating' => 'the customer\'s 1-5 answer to the support-account survey; the export format has no field for it yet',
                'rated_at' => 'when the survey answer arrived (see rating)',
                'survey_asked_at' => 'the once-per-ticket claim of the support-account survey — an operational guard',
            ],
        ],
        'ticket_messages' => [
            'sections' => ['tickets'],
            'exported' => ['ticket_id', 'sender', 'body', 'reaction', 'staff_reaction', 'read_at', 'created_at', 'attachment_type', 'attachment_name',
                'attachment_mime', 'attachment_size', 'is_internal', 'author_id', 'edited_at'],
            'excluded' => [
                'id' => self::ROW_ID,
                'updated_at' => self::TOUCHED,
                'attachment_file_id' => 'a Telegram file handle only this bot can download',
                'attachment_path' => 'our storage path; the file itself is not in the export',
                'delivered_message_id' => 'Telegram message id in the customer\'s chat',
                'peer_read_at' => 'when the customer read a reply sent through the support account (read receipt) — Telegram-side state',
            ],
        ],
        'feedbacks' => [
            'sections' => ['feedback'],
            'exported' => ['bot_user_id', 'order_id', 'account_ref', 'kind', 'score', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED,
                'plan_id' => 'the product a rating is for is the one on its order (order_id → tracking code), which the file already carries'],
        ],
        'raffles' => [
            'sections' => ['raffles'],
            'exported' => ['title', 'description', 'status', 'prizes', 'conditions', 'ends_at', 'opened_at', 'drawn_at', 'created_by',
                'drawn_by', 'created_at', 'repeat', 'repeat_minute', 'repeat_weekday', 'series_id', 'round', 'next_round_id'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'raffle_entries' => [
            'sections' => ['raffle_entries', 'raffles'],
            'exported' => ['raffle_id', 'bot_user_id', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'updated_at' => self::TOUCHED],
        ],
        'raffle_winners' => [
            'sections' => ['raffles'],
            'exported' => ['raffle_id', 'bot_user_id', 'rank', 'status', 'delivery', 'replaced_at', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'updated_at' => self::TOUCHED],
        ],
        'scheduled_broadcasts' => [
            'sections' => ['scheduled_broadcasts'],
            'exported' => ['segment', 'message', 'send_at', 'sent_at', 'admin_chat_id', 'created_at', 'photo', 'media_type', 'no_preview',
                'parse_mode', 'button', 'channels', 'pin'],
            'partial' => ['photo' => ['only whether there was one (has_photo): the value is a Telegram file handle']],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'updated_at' => self::TOUCHED],
        ],
        'tenant_admins' => [
            'sections' => ['admins'],
            'exported' => ['telegram_id', 'username', 'name', 'password_set_at', 'last_login_at', 'created_at'],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'password' => 'SECRET — password hash',
                'remember_token' => 'SECRET — login token',
                'updated_at' => self::TOUCHED,
            ],
        ],
        'resellers' => [
            'sections' => ['resellers', 'reseller_transactions', 'catalog'],
            'exported' => ['bot_user_id', 'tenant_id', 'tier', 'credit', 'discount_percent', 'limits', 'retail_prices',
                'allow_sub_resellers', 'status', 'created_at', 'expires_at', 'credit_ceiling', 'monthly_min', 'email',
                'api_enabled', 'max_bots', 'exemptions'],
            'excluded' => [
                'id' => self::ROW_ID,
                'parent_tenant_id' => self::SHOP,
                'password' => 'SECRET — password hash',
                'panel_token' => 'SECRET — reseller API token',
                'remember_token' => 'SECRET — login token',
                'webhook_url' => 'the reseller\'s own endpoint; may carry credentials',
                'webhook_secret' => 'SECRET',
                'updated_at' => self::TOUCHED,
                // A removed reseller («🗑 حذف نماینده») is out of the shop; its row is never exported.
                'deleted_at' => 'a removed reseller is not part of the shop any more',
                'price_level_id' => 'points at a «💲 سطح قیمت» row, which is not exported (see EXCLUDED_TABLES) — re-assigned from the reseller card',
                // «🎖 امتیاز اعتماد» (Support\ResellerTrust): derived from the ledger and orders on every run, and
                // the level it drives is not exported either.
                'trust_score' => 'derived: recomputed daily from the ledger (Support\ResellerTrust)',
                'trust_computed_at' => 'bookkeeping of the derived trust score',
                'level_locked' => 'pins the price level, which is not exported (see EXCLUDED_TABLES)',
                'level_below_since' => 'demotion-grace clock of the automatic level; restarts by itself',
            ],
        ],
        'reseller_transactions' => [
            'sections' => ['reseller_transactions'],
            'exported' => ['reseller_id', 'amount', 'type', 'balance_after', 'reference_type', 'reference_id', 'description', 'created_at'],
            'excluded' => ['id' => self::ROW_ID, 'updated_at' => self::TOUCHED],
        ],
        'audit_logs' => [
            'sections' => ['activity_log'],
            'exported' => ['actor_type', 'actor_id', 'action', 'subject_type', 'changes', 'created_at'],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'subject_id' => self::ROW_ID,
                'ip' => 'network address of whoever acted — for the operator, ours',
                'updated_at' => self::TOUCHED,
            ],
        ],
        'categories' => [
            'sections' => ['catalog'],
            'exported' => ['name', 'icon', 'default_duration_days', 'sort_order', 'is_visible', 'kind', 'parent_id', 'subtitle', 'intro', 'button_style'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
        'plans' => [
            'sections' => ['catalog'],
            'exported' => ['category_id', 'name', 'duration_days', 'data_limit_gb', 'ip_limit', 'protocols', 'price_retail', 'price_reseller',
                'visibility', 'stock', 'badges', 'is_active', 'sort_order', 'is_manual', 'start_on_first_use', 'description', 'billing',
                'price_per_gb', 'warranty_days', 'kind', 'daily_cap', 'delivery_note',
                'recipient_mode',
                'unit_label', 'unit_price', 'unit_min', 'unit_max',
                'unit_step', 'quantity_presets', 'allow_custom_quantity', 'price_currency', 'price_foreign', 'duration_hours',
                'activation_text', 'data_reset', 'button_style', 'fair_use'],
            'excluded' => ['id' => self::ROW_ID,
                'requires_approval' => 'legacy per-plan approval flag, no longer set by any screen',
                'delivery_hours' => 'legacy delivery-time hint, no longer set by any screen',
                'pricing_mode' => 'how a unit product is priced; derived from the unit fields that are exported',
                'pricing_rule' => 'manual-price marker of a unit product; derived from the unit fields that are exported',
                'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED,
            ],
        ],
        'plan_location' => [
            'sections' => ['catalog'],
            'exported' => ['plan_id', 'location_id', 'price_delta'],
            'excluded' => ['id' => self::ROW_ID],
        ],
        'plan_group_prices' => [
            'sections' => ['catalog'],
            'exported' => ['user_group_id', 'plan_id', 'price'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
        'plan_fields' => [
            'sections' => ['catalog'],
            'exported' => ['plan_id', 'key', 'label', 'type', 'options', 'is_required', 'help', 'min_value', 'max_value', 'sort_order'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
        'info_blocks' => [
            'sections' => ['catalog'],
            'exported' => ['plan_id', 'category_id', 'type', 'title', 'body', 'sort_order'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
        'price_tiers' => [
            'sections' => ['catalog'],
            'exported' => ['group_id', 'panel_type', 'min_gb', 'price_per_gb', 'price_per_day'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
        'panels' => [
            'sections' => ['catalog'],
            'exported' => ['type', 'name', 'sub_url_base', 'status', 'meta', 'audience', 'price_per_gb', 'price_per_day',
                'monthly_cost', 'cost_per_gb', 'sale_quota_gb', 'sold_gb', 'sort_order'],
            'partial' => ['meta' => ['display_color', 'display_emoji'], 'sub_url_base' => ['credential-stripped']],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'base_url' => 'SECRET — the admin address, often with a login in it',
                'username' => 'SECRET — panel login',
                'password' => 'SECRET — panel password',
                'token' => 'SECRET — panel API token',
                'health' => 'probe diagnostics',
                'last_health_at' => 'probe bookkeeping',
                'created_at' => self::CATALOG_STAMP,
                'updated_at' => self::TOUCHED,
            ],
        ],
        'locations' => [
            'sections' => ['catalog'],
            'exported' => ['panel_id', 'name', 'flag', 'capacity', 'sale_enabled', 'sort_order', 'remote_name', 'remote_kind',
                'protocol', 'port', 'remote_enabled', 'sync_status', 'is_manual', 'vision'],
            'excluded' => [
                'id' => self::ROW_ID,
                'tenant_id' => self::SHOP,
                'external_ref' => 'the inbound\'s id on the panel — meaningful only to the panel API',
                'protocol_defaults' => 'panel-API provisioning template',
                'last_seen_at' => 'panel-sync bookkeeping',
                'last_synced_at' => 'panel-sync bookkeeping',
                'created_at' => self::CATALOG_STAMP,
                'updated_at' => self::TOUCHED,
            ],
        ],
        'panel_transfer_rules' => [
            'sections' => ['catalog'],
            'exported' => ['from_panel_id', 'to_panel_id', 'allowed', 'volume_ratio', 'time_ratio'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
        'user_groups' => [
            'sections' => ['settings'],
            'exported' => ['name', 'discount_percent', 'is_default', 'sort_order', 'min_spend'],
            'excluded' => ['id' => self::ROW_ID, 'tenant_id' => self::SHOP, 'created_at' => self::CATALOG_STAMP, 'updated_at' => self::TOUCHED],
        ],
    ];
}
