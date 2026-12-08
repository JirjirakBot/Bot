@php
    use App\Support\AdminFormat as F;

    $colors = ['new' => '#7060f7', 'renew' => '#38bdf8', 'topup' => '#f472b6', 'other' => '#f59e0b'];
    $total = array_sum(array_column($parts, 'total'));
    $arcs = F::donut(array_column($parts, 'total'));
@endphp
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-chart-pie" /> منابع درآمد</h3>
            <span class="jj-kpi__note">۳۰ روز اخیر</span>
        </header>
        <div class="jj-card__body">
            @if ($total === 0)
                <div class="jj-empty"><x-filament::icon icon="heroicon-o-chart-pie" /> در ۳۰ روز اخیر فروشی ثبت نشده است.</div>
            @else
                <div class="jj-donut">
                <div class="jj-legend">
                    @foreach ($parts as $i => $p)
                        <div class="jj-legend__item">
                            <i style="background: {{ $colors[$p['key']] ?? '#94a3b8' }}"></i>
                            <span>{{ $p['label'] }}</span>
                            <b>{{ \App\Support\Jalali::digits($arcs[$i]['share'].'٪') }}</b>
                        </div>
                    @endforeach
                </div>
                <svg viewBox="0 0 100 100" role="img" aria-label="سهم هر منبع از درآمد">
                    <circle cx="50" cy="50" r="42" fill="none" stroke="var(--app-line)" stroke-width="12"/>
                    @foreach ($parts as $i => $p)
                        @if ($p['total'] > 0)
                            <circle cx="50" cy="50" r="42" fill="none" stroke="{{ $colors[$p['key']] ?? '#94a3b8' }}" stroke-width="12"
                                stroke-dasharray="{{ $arcs[$i]['dash'] }} {{ $arcs[$i]['gap'] }}" stroke-dashoffset="{{ $arcs[$i]['offset'] }}"
                                transform="rotate(-90 50 50)"/>
                        @endif
                    @endforeach
                    <text x="50" y="49" text-anchor="middle" font-size="11" font-weight="900" fill="var(--app-ink)">{{ F::compact($total) }}</text>
                    <text x="50" y="61" text-anchor="middle" font-size="6.5" fill="var(--app-muted)">تومان</text>
                </svg>
                </div>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
