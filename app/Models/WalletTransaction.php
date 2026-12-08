<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasTrackingNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransaction extends Model
{
    use BelongsToTenant, HasTrackingNumber;

    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
    ];

    /**
     * What each ledger entry is called — the single source of truth, so the customer's own history
     * and the admin's view of it cannot describe the same row differently.
     *
     * `metered` was missing from the customer screen's own copy of this list and rendered as the raw
     * English key, which is what having two copies costs.
     *
     * @var array<string, string>
     */
    public const TYPE_LABELS = [
        'topup' => 'شارژ کیف پول',
        'purchase' => 'خرید',
        'refund' => 'بازپرداخت',
        'commission' => 'پاداش معرفی',
        'cashback' => 'کش‌بک',
        'adjustment' => 'تعدیل / انتقال',
        'metered' => 'مصرف اینترنت',
        'late_payment' => 'پرداخت روی سفارش تسویه‌شده',
    ];

    public static function typeLabel(?string $type): string
    {
        return self::TYPE_LABELS[$type] ?? (string) $type;
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
