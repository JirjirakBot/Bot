{{--
    «فروش بر اساس پروتکل» (ProtocolSplitWidget): the whole split as one segmented bar, then each
    protocol as a ranked row — its share, its order count, its own bar. A plan sold with several
    protocols counts once for each, so the shares are of protocol sales, not of orders.
--}}
@php
    use App\Support\AdminFormat as F;

    $total = array_sum($counts);
    $rows = [];
    foreach (array_keys($counts) as $i => $proto) {
        $rows[] = [
            'name' => $proto,
            'n' => $counts[$proto],
            'share' => $total > 0 ? $counts[$proto] / $total * 100 : 0,
            'color' => $colors[$i] ?? '#94a3b8',
        ];
    }
    $lead = $rows[0] ?? null;
@endphp
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <div>
                <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-shield-check" /> فروش بر اساس پروتکل</h3>
                <p class="jj-card__sub">سهم هر پروتکل از فروش ۹۰ روز اخیر</p>
            </div>
        </header>
        <div class="jj-card__body">
            @if ($total === 0)
                <div class="jj-empty"><x-filament::icon icon="heroicon-o-shield-check" /> در ۹۰ روز اخیر فروشی با پروتکل مشخص ثبت نشده است.</div>
            @else
                <div class="jj-proto__lead">
                    <span class="jj-proto__total"><strong>{{ F::num($total) }}</strong> فروش</span>
                    <span class="jj-proto__top">پرفروش‌ترین: <b class="jj-ltr">{{ $lead['name'] }}</b></span>
                </div>

                <div class="jj-proto__stack" role="img" aria-label="سهم هر پروتکل از فروش">
                    @foreach ($rows as $r)
                        <span style="flex-grow: {{ max(0.6, $r['share']) }}; background: {{ $r['color'] }}" title="{{ $r['name'] }}"></span>
                    @endforeach
                </div>

                <ul class="jj-proto">
                    @foreach ($rows as $r)
                        <li class="jj-proto__row" style="--proto: {{ $r['color'] }}">
                            <span class="jj-proto__chip" aria-hidden="true">{{ mb_substr($r['name'], 0, 1) }}</span>
                            <span class="jj-proto__name jj-ltr">{{ $r['name'] }}</span>
                            <span class="jj-proto__n">{{ F::num($r['n']) }} فروش</span>
                            <b class="jj-proto__pct">{{ \App\Support\Jalali::digits((string) round($r['share'])) }}٪</b>
                            <span class="jj-proto__bar"><i style="width: {{ max(2, round($r['share'], 1)) }}%"></i></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
