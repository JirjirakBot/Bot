<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\PlanField;
use App\Support\FormSecrets;
use Illuminate\Console\Command;

/**
 * Which stored order-form answers look like a password or a code — counted, never printed.
 *
 * Before «🔒 اطلاعات محرمانه» existed, a shop asking for a login used a plain text field, so those
 * answers sit in `orders.meta.answers` and `service_orders.answers` in plain text, for good. This
 * finds them by the question's WORDING (PlanField::soundsSecret) and reports how many, per shop and
 * plan, by order state and age — the input to a retention decision, which is a human's.
 *
 * Read-only by design: no value is shown, decrypted or written, and there is no «fix» flag. Purging
 * history is a reviewed release step, not something a diagnostic does on the side.
 */
class FormSecretsAuditCommand extends Command
{
    protected $signature = 'bot:form-secrets-audit {--tenant= : Only this shop id}';

    protected $description = 'Count stored order-form answers that look like passwords or codes (never prints them)';

    public function handle(): int
    {
        $rows = [];
        $query = Order::query()->withoutGlobalScopes()->whereNotNull('meta->answers')
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('tenant_id', (int) $t));

        $query->select(['id', 'tenant_id', 'plan_id', 'status', 'created_at', 'meta'])->chunkById(500, function ($orders) use (&$rows): void {
            foreach ($orders as $order) {
                $fields = $this->secretFields($order->meta['answers'] ?? null);
                if ($fields === []) {
                    continue;
                }
                $bucket = match ($order->status) {
                    'pending', 'paid', 'provisioning' => 'open',
                    'active' => 'delivered',
                    default => 'closed',
                };
                $key = $order->tenant_id.'|'.($order->plan_id ?? 0);
                $rows[$key] ??= ['tenant' => $order->tenant_id, 'plan' => $order->plan_id ?? '—', 'open' => 0, 'delivered' => 0, 'closed' => 0, 'oldest' => $order->created_at, 'newest' => $order->created_at, 'labels' => []];
                $rows[$key][$bucket]++;
                $rows[$key]['oldest'] = min($rows[$key]['oldest'], $order->created_at);
                $rows[$key]['newest'] = max($rows[$key]['newest'], $order->created_at);
                $rows[$key]['labels'] += $fields;
            }
        });

        if ($rows === []) {
            $this->info('No stored answers look like a password or a code.');

            return self::SUCCESS;
        }

        $this->table(['shop', 'plan', 'open', 'delivered', 'closed', 'oldest', 'newest', 'questions (labels only)'], array_map(fn (array $r) => [
            $r['tenant'], $r['plan'], $r['open'], $r['delivered'], $r['closed'],
            $r['oldest']?->toDateString(), $r['newest']?->toDateString(),
            implode(' · ', array_keys($r['labels'])),
        ], array_values($rows)));
        $this->line('Values were not read out, decrypted or changed.');

        return self::SUCCESS;
    }

    /** @return array<string,true> question label => true, for answers that still hold a secret-looking value */
    private function secretFields(mixed $answers): array
    {
        $found = [];
        foreach (is_array($answers) ? $answers : [] as $a) {
            if (! is_array($a) || trim((string) ($a['value'] ?? '')) === '' || ! empty($a['purged'])) {
                continue;
            }
            $label = (string) ($a['label'] ?? '');
            if (FormSecrets::isSecret($a) || ((string) ($a['type'] ?? '') !== PlanField::FILE && PlanField::soundsSecret($label))) {
                $found[mb_substr($label, 0, 40)] = true;
            }
        }

        return $found;
    }
}
