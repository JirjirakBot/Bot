<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Panel;
use App\Panels\Data\LocationInfo;
use App\Panels\PanelAdapterFactory;
use App\Support\Jalali;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PanelNodeSyncService
{
    /** Inbound protocols new enough that a client is not built on them until an admin says so. */
    public const NOT_YET_SOLD = ['masque', 'tuic', 'mtproto', 'amneziawg'];

    public function __construct(private readonly PanelAdapterFactory $adapters) {}

    /**
     * A new x-ui inbound on a protocol from that list. Only the x-ui family: the same names are old,
     * working protocols elsewhere — TUIC on S-UI and VPN-UI, AmneziaWG on VPN-UI and WGDashboard — and
     * holding those back would leave a seller's new server unsold for no reason.
     */
    public static function notYetSold(Panel $panel, LocationInfo $node): bool
    {
        return in_array($panel->type, ['3x-ui', 'alireza'], true)
            && in_array(strtolower((string) $node->protocol), self::NOT_YET_SOLD, true);
    }

    /**
     * A panel that answers «no inbounds» while we hold some is a panel to distrust, not to obey.
     *
     * The missing sweep below stops sales on every node the panel did not mention, and an empty
     * list mentions none of them — so ONE unhappy answer closed a whole server's catalogue. And
     * the unhappy answers are not exotic: an admin account that has lost permission to read the
     * inbound list, a token whose scope changed, a reverse proxy or Cloudflare page returning 200
     * with a body that parses to nothing, a fork whose payload shape moved. All of those arrive
     * here as `success: true` and zero nodes.
     *
     * The consequences are not symmetrical either. Believing a wrong «zero» costs the seller every
     * sale on that panel until somebody notices; disbelieving a real «zero» costs one row staying
     * marked sellable on a panel that has genuinely been emptied, and the very next create attempt
     * on it fails loudly with the panel's own words. So an empty list against a non-empty catalogue
     * is refused, and the seller is told which one it is.
     */
    public const EMPTY_PAYLOAD = 'panel_reported_no_nodes';

    /** @return array{found:int, added:int, updated:int, missing:int, refused:?string} */
    public function sync(Panel $panel): array
    {
        $adapter = $this->adapters->make($panel);
        try {
            $discovered = $adapter->listLocations();
        } catch (\Throwable $e) {
            // Recorded before it is re-thrown, so «آخرین همگام‌سازی ناموفق بود» is a fact a screen
            // can show. Nothing was written, so nothing sellable changed — which is the point.
            $this->stamp($panel, null, $e->getMessage(), $adapter->permissionGaps());

            throw $e;
        }
        $gaps = $adapter->permissionGaps();

        $unique = [];
        foreach ($discovered as $node) {
            if ($node instanceof LocationInfo && trim($node->ref) !== '') {
                $unique[trim($node->ref)] = $node;
            }
        }
        $nodes = array_values($unique);

        $held = Location::where('tenant_id', $panel->tenant_id)
            ->where('panel_id', $panel->id)
            ->where('is_manual', false)
            ->count();

        if ($nodes === [] && $held > 0) {
            $stats = ['found' => 0, 'added' => 0, 'updated' => 0, 'missing' => 0, 'refused' => self::EMPTY_PAYLOAD];
            $this->stamp($panel, $stats, 'پنل هیچ '.self::resourceTerm($panel).'ی برنگرداند، در حالی که '
                .$held.' مورد ثبت‌شده داریم؛ برای جلوگیری از قطع فروش، چیزی تغییر نکرد.', $gaps);

            return $stats;
        }

        $refs = [];
        $stats = ['found' => count($nodes), 'added' => 0, 'updated' => 0, 'missing' => 0, 'refused' => null];

        DB::transaction(function () use ($panel, $nodes, &$refs, &$stats): void {
            foreach ($nodes as $node) {
                $ref = trim($node->ref);
                $remoteName = trim($node->name) !== '' ? trim($node->name) : self::resourceLabel($panel).' '.$ref;
                $refs[] = $ref;
                $existing = Location::where('tenant_id', $panel->tenant_id)
                    ->where('panel_id', $panel->id)
                    ->where('external_ref', $ref)
                    ->lockForUpdate()
                    ->first();
                $safe = $this->safeMetadata($node);
                $attributes = [
                    'remote_name' => mb_substr($remoteName, 0, 255),
                    'remote_kind' => self::resourceKind($panel),
                    'protocol' => $node->protocol ? mb_substr(strtolower($node->protocol), 0, 24) : null,
                    'port' => $safe['port'],
                    'remote_enabled' => $node->enabled,
                    'sync_status' => $node->enabled ? 'synced' : 'disabled',
                    'is_manual' => false,
                    'last_seen_at' => now(),
                    'last_synced_at' => now(),
                    'protocol_defaults' => array_filter([
                        'protocol' => $node->protocol,
                        'network' => $node->network ?? $safe['network'],
                        'transport' => $safe['transport'],
                        'security' => $node->security ?? $safe['security'],
                        // An adapter that read the transport has already decided the flow — null included
                        // (ws/grpc/xhttp take no Vision, nor does an inbound with `disableFlow`). Guessing
                        // again here, without the network, put Vision back on exactly those.
                        'flow' => $node->network !== null
                            ? $node->flow
                            : ($node->flow ?? LocationInfo::visionFlow($node->protocol, $node->security ?? $safe['security'], $safe['network'])),
                        // 3x-ui's «Disable Flow»: kept so «🔐 Vision» can say that this, not the
                        // transport, is why the inbound takes none.
                        // MikroTik: the profile's length, so a renewal that does not match it is refused at the sale.
                        'validity_seconds' => $node->raw['validity_seconds'] ?? null,
                        'flow_disabled' => ($node->raw['disableFlow'] ?? false) === true ? true : null,
                    ], fn ($value) => $value !== null && $value !== ''),
                ];

                if ($existing) {
                    // Some sources (notably PasarGuard groups) do not report a protocol.
                    // In that case keep the admin's explicit protocol choice.
                    if (! $node->protocol) {
                        unset($attributes['protocol']);
                    }
                    // Preserve the admin's display name. Legacy rows with no remote_name are
                    // considered custom if their current name differs from the discovered name.
                    if (trim((string) $existing->name) === '' || $existing->name === $existing->remote_name) {
                        $attributes['name'] = mb_substr($remoteName, 0, 255);
                    }
                    if (! $node->enabled) {
                        $attributes['sale_enabled'] = false;
                    }
                    $existing->update($attributes);
                    $stats['updated']++;
                } else {
                    Location::create(array_merge($attributes, [
                        'tenant_id' => $panel->tenant_id,
                        'panel_id' => $panel->id,
                        'external_ref' => $ref,
                        'name' => mb_substr($remoteName, 0, 255),
                        // A protocol this bot does not yet build clients for arrives OFF for sale: 3x-ui
                        // 3.9–3.10 added MASQUE, TUIC, MTProto and AmneziaWG inbounds, and one of them
                        // landing in a plan's «all inbounds» set fails the whole service build. The
                        // admin can switch it on once they have checked it works.
                        'sale_enabled' => $node->enabled && ! self::notYetSold($panel, $node),
                        'sort_order' => ((int) Location::where('tenant_id', $panel->tenant_id)
                            ->where('panel_id', $panel->id)->max('sort_order')) + 10,
                    ]));
                    $stats['added']++;
                }
            }

            // Never delete a disappeared remote node: historical orders still refer to it.
            // Stop new sales and mark it missing so the admin can investigate or delete safely.
            $missing = Location::where('tenant_id', $panel->tenant_id)
                ->where('panel_id', $panel->id)
                ->where('is_manual', false)
                ->when($refs !== [], fn ($q) => $q->whereNotIn('external_ref', array_unique($refs)))
                ->when($refs === [], fn ($q) => $q)
                ->get();
            foreach ($missing as $location) {
                $location->update([
                    'remote_enabled' => false,
                    'sync_status' => 'missing',
                    'sale_enabled' => false,
                    'last_synced_at' => now(),
                ]);
                $stats['missing']++;
            }

        });

        // Where a new sale's subscription link will point, read while we are talking to the panel
        // anyway. Best-effort: a panel that will not say leaves the line off, never the sync.
        if (method_exists($adapter, 'subscriptionOrigin')) {
            try {
                $stats['sub_origin'] = $adapter->subscriptionOrigin();
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->stamp($panel, $stats, null, $gaps);

        return $stats;
    }

    /**
     * The panel's sync state, on the panel, where every screen can read it.
     *
     * `meta['node_sync']` already held the counts and the timestamp of the last SUCCESSFUL pass,
     * and nothing held the last failure — a sync that could not authenticate DM'd the admin who
     * asked for it and left no trace, so «آخرین همگام‌سازی» kept reporting a pass from three weeks
     * ago as if the catalogue were current. The failure now sits beside the counts and is cleared
     * by the next pass that works, which is what makes an old timestamp readable as a warning.
     *
     * @param  array<string,mixed>|null  $stats  null when the pass never got as far as counting
     */
    /** @param  list<string>  $gaps  the permissions the panel refused this account — PanelAdapter::permissionGaps() */
    private function stamp(Panel $panel, ?array $stats, ?string $error, array $gaps = []): void
    {
        $meta = $panel->meta ?? [];
        $previous = is_array($meta['node_sync'] ?? null) ? $meta['node_sync'] : [];

        $meta['node_sync'] = array_merge(
            $error === null ? [] : $previous,   // a failure keeps the last good counts visible
            $stats ?? [],
            [
                'at' => now()->toIso8601String(),
                'ok' => $error === null,
                'error' => $error === null ? null : mb_substr($error, 0, 400),
                // Written on success and failure alike, and as [] when there are none: a gap closed
                // by the panel owner must leave the screen the same day, not at the next failure.
                'limits' => array_values($gaps),
            ],
        );

        $panel->update(['meta' => $meta]);
    }

    /**
     * «Last synced …», in one line, with the failure named when there was one.
     *
     * Written once and shown on both screens that talk about a panel's locations, because the
     * question they were both silent about is the same one: how old is this list? Node discovery
     * had no schedule at all until `bot:sync-panel-nodes`, so a shop's location list could be
     * months stale and every screen presented it as current — «🟢 قابل فروش» on an inbound the
     * seller had deleted from their panel in the spring.
     *
     * A failure is shown WITH the age of the last good pass, not instead of it: «همگام‌سازی نشد»
     * on its own leaves the admin unable to tell whether they are looking at yesterday's list or
     * last quarter's, which is the difference between «I will fix it later» and «stop selling now».
     */
    public static function freshnessLine(Panel $panel): string
    {
        $state = is_array($panel->meta['node_sync'] ?? null) ? $panel->meta['node_sync'] : null;

        if ($state === null || empty($state['at'])) {
            return '🔄 همگام‌سازی: هنوز انجام نشده — فهرست زیر ممکن است با پنل یکی نباشد.
';
        }

        // The Jalali stamp AND how long ago, because the two answer different halves of «is this
        // current?» — a date alone makes the reader do the arithmetic, and «۳ ماه پیش» alone is
        // not something an admin can put in a support message.
        $at = Carbon::parse($state['at']);
        $when = Jalali::dateTime($at).' ('.$at->diffForHumans().')';
        $failed = array_key_exists('ok', $state) && $state['ok'] === false;

        if (! $failed) {
            return "🔄 آخرین همگام‌سازی: {$when} ✅
".self::limitsLine($state, $panel).self::subOriginLine($state);
        }

        return "🔄 آخرین همگام‌سازی: {$when} ❌ ناموفق
"
            .'   ↳ '.mb_substr((string) ($state['error'] ?? 'دلیل ثبت نشده است.'), 0, 200).'
'
            .'   ↳ فهرست زیر از آخرین همگام‌سازی موفق است و ممکن است قدیمی باشد.
'.self::limitsLine($state, $panel);
    }

    /**
     * Which domain a NEW sale's subscription link carries, and — when it is not the panel's own
     * address — why.
     *
     * A shop changed its panel's subscription address and every new sale still went out on the old
     * domain. It was not the bot: PasarGuard lets an ADMIN carry its own subscription domain, which
     * beats the panel-wide address, and the admin the bot logs in with had the old one. Nothing on
     * any screen said so, so the shop concluded the bot had a cache.
     *
     * @param  array<string,mixed>  $state
     */
    private static function subOriginLine(array $state): string
    {
        $origin = is_array($state['sub_origin'] ?? null) ? $state['sub_origin'] : null;
        if ($origin === null || empty($origin['domain'])) {
            return '';
        }
        $line = '🔗 دامنهٔ لینک اشتراک خریدهای جدید: '.$origin['domain']."\n";
        if (empty($origin['overridden']) && ! empty($origin['from_admin'])) {
            $line .= '   ↳ از تنظیمِ خودِ ادمین «'.($origin['admin'] ?? '?').'» در پنل؛ تغییر آدرس کلی پنل روی آن اثری ندارد.'."\n";
        }
        if (! empty($origin['overridden'])) {
            $line .= '   ↳ این دامنه روی خودِ ادمین «'.($origin['admin'] ?? '?').'» در پنل تنظیم شده و بر آدرس کلی پنل'
                .(! empty($origin['panel_prefix']) ? ' ('.$origin['panel_prefix'].')' : '').' مقدم است. '
                .'برای عوض کردنش، دامنهٔ اشتراکِ همین ادمین را در پنل خالی یا عوض کنید.'."\n";
        }

        return $line;
    }

    /**
     * What the panel account may not read, and what that costs — one line, only when it costs
     * something the seller can act on.
     *
     * The case this exists for: a PasarGuard operator account without `cores.read` (and usually
     * `groups.read`). The bot still lists the groups, but cannot tell a WireGuard group from an xray
     * one, and «the bot does not recognise my WireGuard core» was reported as a bug when it was a
     * permission. Two remedies, both named: grant the permission, or label the location by hand —
     * «📡 پروتکل» on the location keeps a hand-set protocol across every later sync.
     *
     * @param  array<string,mixed>  $state
     */
    private static function limitsLine(array $state, ?Panel $panel = null): string
    {
        $limits = array_values(array_filter((array) ($state['limits'] ?? []), 'is_string'));
        if ($limits === []) {
            return '';
        }

        // Ovira's gaps are the API TOKEN's permissions, and what they cost is sales and locations — not a protocol label.
        if ($panel?->type === 'ovira') {
            return '⚠️ توکن API این پنل دسترسی «'.implode('، ', $limits).'» را ندارد؛ بدون آن، بعضی کارهای ربات روی این پنل (ساخت، تمدید، ریست حجم یا خواندن لوکیشن‌ها) انجام نمی‌شود.
'
                .'   ↳ در Ovira ← Settings ← API توکن تازه‌ای با این دسترسی‌ها بسازید و در «✏️ ویرایش» پنل جایگزین کنید.
';
        }

        return '⚠️ ادمین پنل اجازهٔ «'.implode('، ', $limits).'» را ندارد؛ پروتکل گروه‌ها (مثل WireGuard) از پنل خوانده نمی‌شود.
'
            .'   ↳ یا این دسترسی‌ها را در پنل به همین ادمین بدهید، یا در لوکیشن WireGuard، «📡 پروتکل» را روی WireGuard بگذارید (همگام‌سازی آن را حفظ می‌کند).
';
    }

    public static function resourceKind(Panel $panel): string
    {
        return match ($panel->type) {
            '3x-ui', 'alireza' => 'inbound',
            'marzban' => 'inbound_tag',
            'pasarguard' => 'group',
            'wgdashboard' => 'configuration',
            'wgpanel' => 'node_pool',
            'nexora' => 'template',
            'remnawave' => 'internal_squad',
            'mikrotik' => 'profile',
            'ibsng' => 'group',
            'wgmate' => 'server',
            'ovira' => 'group_or_inbound',
            default => 'node',
        };
    }

    /**
     * What the panel itself calls the thing we provision onto — the long, explicit form.
     *
     * Worth being pedantic about, because «نود» is the wrong word for all four of them. A NODE, in
     * Marzban's and PasarGuard's own vocabulary, is a separate SERVER attached to a master panel
     * («Germany + USA, one master one slave»). This app never touches that concept: it never calls
     * their /api/nodes at all. What it lists is an inbound (x-ui family), an inbound TAG (Marzban)
     * or a GROUP (PasarGuard) — none of which is a server. Calling those "nodes" told sellers they
     * were choosing a machine when they were choosing a listener.
     *
     * So: the app-wide concept is a LOCATION (the `Location` model, «لوکیشن» on screen), and where
     * a single panel is in context we use that panel's own term instead of inventing one.
     */
    public static function resourceLabel(Panel|string|null $panel): string
    {
        $type = $panel instanceof Panel ? $panel->type : $panel;

        return match ($type) {
            '3x-ui' => 'اینباند (Inbound) در 3x-ui',
            'alireza' => 'اینباند (Inbound) در x-ui علیرضا',
            'marzban' => 'تگ اینباند (Inbound Tag) در Marzban',
            'pasarguard' => 'گروه (Group) در PasarGuard',
            'wgdashboard' => 'کانفیگ (Configuration) در WGDashboard',
            'wgpanel' => 'مجموعهٔ نودهای WGPanel جیرجیرک',
            'nexora' => 'قالب (Template) در Nexora',
            'remnawave' => 'اسکواد داخلی (Internal Squad) در Remnawave',
            'mikrotik' => 'پروفایل (Profile) در User Manager میکروتیک',
            'ibsng' => 'گروه (Group) در IBSng',
            'wgmate' => 'سرور (Server) در WG-Mate',
            'ovira' => 'گروه (Group) یا اینباند (Inbound) در Ovira',
            default => 'منبع پنل',
        };
    }

    /**
     * The same thing in two or three words, for headings, buttons and inline counts where the long
     * form does not fit. Plural because that is how it reads in a list heading.
     */
    public static function resourceTerm(Panel|string|null $panel): string
    {
        $type = $panel instanceof Panel ? $panel->type : $panel;

        return match ($type) {
            '3x-ui', 'alireza' => 'اینباند',
            'marzban' => 'تگ اینباند',
            'pasarguard' => 'گروه',
            'wgdashboard' => 'کانفیگ',
            'wgpanel' => 'مجموعهٔ نود',
            'nexora' => 'قالب',
            'remnawave' => 'اسکواد',
            'mikrotik' => 'پروفایل',
            'ibsng' => 'گروه',
            'wgmate' => 'سرور',
            'ovira' => 'گروه/اینباند',
            default => 'منبع',
        };
    }

    /** @return array{port:?int,network:?string,transport:?string,security:?string} */
    private function safeMetadata(LocationInfo $node): array
    {
        $raw = $node->raw;
        $stream = $raw['streamSettings'] ?? $raw['stream_settings'] ?? [];
        if (is_string($stream)) {
            $decoded = json_decode($stream, true);
            $stream = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($stream)) {
            $stream = [];
        }

        return [
            'port' => ($raw['port'] ?? $raw['listen_port'] ?? null) !== null
                ? max(0, min(65535, (int) ($raw['port'] ?? $raw['listen_port'])))
                : null,
            'network' => isset($raw['network']) ? mb_substr((string) $raw['network'], 0, 32) : null,
            'transport' => isset($stream['network']) ? mb_substr((string) $stream['network'], 0, 32) : null,
            'security' => isset($stream['security']) ? mb_substr((string) $stream['security'], 0, 32) : null,
        ];
    }
}
