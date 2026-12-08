@php
    use App\Filament\Resources\Customers\CustomerResource;
    use App\Filament\Resources\Panels\PanelResource;
    use App\Filament\Resources\Payments\PaymentResource;
    use App\Filament\Pages\ShopSettings;

    $a = app(\App\Services\AdminDashboard::class)->attention();
    $waiting = \App\Support\AdminAttention::open();
    // A tile carries the count of what is waiting behind it — the shortcut is also the signal.
    $quick = [
        ['label' => 'کاربران', 'icon' => 'heroicon-o-users', 'url' => CustomerResource::getUrl('index'), 'n' => 0],
        ['label' => 'تنظیمات فروشگاه', 'icon' => 'heroicon-o-building-storefront', 'url' => ShopSettings::getUrl(), 'n' => 0],
        ['label' => 'سرورها', 'icon' => 'heroicon-o-server-stack', 'url' => PanelResource::getUrl('index'), 'n' => $a['servers']],
        ['label' => 'پرداخت‌ها', 'icon' => 'heroicon-o-credit-card', 'url' => PaymentResource::getUrl('index'), 'n' => $a['receipts']],
    ];
@endphp
<x-filament-widgets::widget>
    <section class="jj-hero" aria-labelledby="jj-hero-title">
        @if ($art)
            {{-- Above the fold: loaded with the page, sized by CSS, so nothing shifts when it arrives. --}}
            <img src="{{ $art }}" alt="" class="jj-hero__art" fetchpriority="high" decoding="async">
        @else
            <span class="jj-hero__stars" aria-hidden="true"></span>
        @endif
        @if ($mascot && ! $art)
            <img src="{{ $mascot }}" alt="" class="jj-hero__mascot" width="240" height="240" decoding="async">
        @endif

        <span class="jj-hero__date">
            <x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4" />
            {{ $weekday }} {{ $date }}
        </span>

        <div class="jj-hero__copy">
            <h2 id="jj-hero-title" class="jj-hero__title">به پنل مدیریت جیرجیرک خوش آمدید</h2>
            <p class="jj-hero__lead">همه‌چیز برای ساخت و مدیریت ربات‌های فروش VPN، یک‌جا.</p>
            {{-- What needs a person today, first thing on the page — not at the bottom of it. --}}
            @if ($waiting !== [])
                <ul class="jj-hero__alerts" aria-label="نیازمند توجه">
                    @foreach ($waiting as $w)
                        <li>
                            <a href="{{ $w['url'] }}" class="jj-hero__alert jj-tone-{{ $w['tone'] }}">
                                <x-filament::icon :icon="$w['icon']" />
                                <strong>{{ \App\Support\AdminFormat::num($w['n']) }}</strong> {{ $w['label'] }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="jj-hero__ok"><x-filament::icon icon="heroicon-o-check-circle" /> کاری منتظر شما نیست؛ همه‌چیز مرتب است.</p>
            @endif
        </div>

        <nav class="jj-quick" aria-label="دسترسی سریع">
            @foreach ($quick as $q)
                <a href="{{ $q['url'] }}" class="jj-quick__item">
                    <span class="jj-quick__icon">
                        <x-filament::icon :icon="$q['icon']" />
                        @if ($q['n'] > 0)
                            <span class="jj-quick__count">{{ $q['n'] > 99 ? '۹۹+' : \App\Support\AdminFormat::num($q['n']) }}</span>
                        @endif
                    </span>
                    {{ $q['label'] }}
                </a>
            @endforeach
        </nav>
    </section>
</x-filament-widgets::widget>
