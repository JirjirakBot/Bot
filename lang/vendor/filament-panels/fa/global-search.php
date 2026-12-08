<?php

// The design's search line names what it finds, instead of Filament's bare «جستجو».
return array_replace_recursive(require base_path('vendor/filament/filament/resources/lang/fa/global-search.php'), [
    'field' => [
        'placeholder' => 'جستجو در فروشگاه‌ها، کاربران، سفارش‌ها…',
    ],
]);
