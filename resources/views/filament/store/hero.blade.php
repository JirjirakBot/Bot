{{--
    The shop dashboard's head (Store\Pages\Dashboard::getHeader): the admin's hero, for one shop —
    its name, what is waiting for its owner (StoreAttention), and the five places a seller goes most,
    each carrying its own count. Real figures only; every count is this shop's.
--}}
@php
    use App\Filament\Store\Resources\Customers\CustomerResource;
    use App\Filament\Store\Resources\Orders\OrderResource;
    use App\Filament\Store\Resources\Panels\PanelResource;
    use App\Filament\Store\Resources\Payments\PaymentResource;
    use App\Filament\Store\Resources\Plans\PlanResource;
    use App\Support\AdminFormat as F;

    $count = fn (string $label) => collect($waiting)->firstWhere('label', $label)['n'] ?? 0;
    $quick = [
        ['label' => 'سفارش‌ها', 'icon' => 'heroicon-o-shopping-bag', 'url' => OrderResource::getUrl('index', panel: 'store'), 'n' => 0],
        ['label' => 'پرداخت‌ها', 'icon' => 'heroicon-o-banknotes', 'url' => PaymentResource::getUrl('index', panel: 'store'), 'n' => $count('رسید در انتظار بررسی')],
        ['label' => 'مشتریان', 'icon' => 'heroicon-o-users', 'url' => CustomerResource::getUrl('index', panel: 'store'), 'n' => 0],
        ['label' => 'پلن‌ها', 'icon' => 'heroicon-o-cube', 'url' => PlanResource::getUrl('index', panel: 'store'), 'n' => 0],
        ['label' => 'سرورها', 'icon' => 'heroicon-o-server-stack', 'url' => PanelResource::getUrl('index', panel: 'store'), 'n' => $count('سرور در دسترس نیست')],
    ];
@endphp
<header class="fi-header jj-store-hero">
    <section class="jj-hero" aria-labelledby="jj-hero-title">
        @if ($art)
            <img src="{{ $art }}" alt="" class="jj-hero__art" fetchpriority="high" decoding="async">
        @else
            <span class="jj-hero__stars" aria-hidden="true"></span>
        @endif

        <span class="jj-hero__date">
            <x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4" />
            {{ $weekday }} {{ $date }}
        </span>

        <div class="jj-hero__copy">
            <h1 id="jj-hero-title" class="jj-hero__title" title="{{ $shop }}">{{ $shop }}</h1>
            <p class="jj-hero__lead">فروشگاه شما در یک نگاه — فروش، مشتریان و سرورها، یک‌جا.</p>
            @if ($waiting !== [])
                <ul class="jj-hero__alerts" aria-label="نیازمند توجه">
                    @foreach ($waiting as $w)
                        <li>
                            <a @if ($w['url']) href="{{ $w['url'] }}" @endif class="jj-hero__alert jj-tone-{{ $w['tone'] }}" title="{{ $w['hint'] }}">
                                <x-filament::icon :icon="$w['icon']" />
                                <strong>{{ F::num($w['n']) }}</strong> {{ $w['label'] }}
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
                            <span class="jj-quick__count">{{ $q['n'] > 99 ? '۹۹+' : F::num($q['n']) }}</span>
                        @endif
                    </span>
                    {{ $q['label'] }}
                </a>
            @endforeach
        </nav>
    </section>
</header>
