<?php

namespace App\Support;

use App\Models\GiftCode;
use App\Models\Tenant;

/**
 * «🎁 کد هدیه» — the writes of the gift-code screen.
 *
 * A gift code is one redemption per person (a unique index on its redemptions); deleting it removes
 * those rows too (cascade), so a re-made code of the same name could be redeemed again.
 */
final class GiftCodeAdmin
{
    /** «🗑 حذف» — the code and, with it, who redeemed it. */
    public static function delete(Tenant $tenant, GiftCode $gift): void
    {
        GiftCode::where('tenant_id', $tenant->id)->where('id', $gift->id)->delete();
    }
}
