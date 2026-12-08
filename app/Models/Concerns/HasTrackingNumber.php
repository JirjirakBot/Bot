<?php

namespace App\Models\Concerns;

/** Assigns a random, non-sequential tracking number on creation. */
trait HasTrackingNumber
{
    protected static function bootHasTrackingNumber(): void
    {
        static::creating(function ($model) {
            if (empty($model->tracking_number)) {
                $model->tracking_number = static::generateTrackingNumber();
            }
        });
    }

    public static function generateTrackingNumber(): string
    {
        do {
            $code = strtoupper(bin2hex(random_bytes(4))); // 8 hex chars, e.g. 3F9A1C7E
        } while (static::query()->where('tracking_number', $code)->exists());

        return $code;
    }
}
