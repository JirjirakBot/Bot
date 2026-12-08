{{-- «سفارش‌های روزانه»: the week at a glance — totals on top, a column per day below (OrdersChartWidget). --}}
@php
    use App\Filament\Resources\Orders\OrderResource;
    use App\Support\AdminFormat as F;

    $max = max(1, ...array_column($days, 'count'));
    $delta = F::delta($total, $previous);
    $best = collect($days)->sortByDesc('count')->first();
    $avg = $total / max(1, count($days));
    $avgText = \App\Support\Jalali::digits(str_replace('.', '٫', (string) round($avg, 1)));
@endphp
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <div>
                <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-calendar-days" /> سفارش‌های روزانه</h3>
                <p class="jj-card__sub">فروش‌های ثبت‌شده در ۷ روز اخیر</p>
            </div>
            <a href="{{ OrderResource::getUrl('index') }}" class="jj-card__link">مشاهده همه</a>
        </header>
        <div class="jj-card__body">
            <dl class="jj-week__sum">
                <div class="jj-week__fig jj-tone-primary">
                    <dt>جمع این هفته</dt>
                    <dd>
                        <strong>{{ F::num($total) }}</strong> سفارش
                        @if ($delta)
                            <span @class(['jj-delta', 'is-up' => $delta['up'], 'is-down' => ! $delta['up']])>{{ $delta['up'] ? '↑' : '↓' }} {{ $delta['text'] }}</span>
                        @endif
                    </dd>
                </div>
                <div class="jj-week__fig jj-tone-sky">
                    <dt>میانگین روزانه</dt>
                    <dd><strong>{{ $avgText }}</strong> سفارش</dd>
                </div>
                <div class="jj-week__fig jj-tone-green">
                    <dt>پرفروش‌ترین روز</dt>
                    <dd>
                        @if ($best && $best['count'] > 0)
                            <strong>{{ $best['label'] }}</strong> · {{ F::num($best['count']) }} سفارش
                        @else
                            <strong>—</strong>
                        @endif
                    </dd>
                </div>
            </dl>

            <ol class="jj-week" aria-label="تعداد سفارش هر روز">
                @foreach ($days as $d)
                    <li @class(['jj-week__day', 'is-today' => $d['today'], 'is-zero' => $d['count'] === 0])>
                        <span class="jj-week__value">{{ F::num($d['count']) }}</span>
                        <span class="jj-week__track">
                            <span class="jj-week__bar" style="height: {{ max(4, round($d['count'] / $max * 100)) }}%"></span>
                        </span>
                        <span class="jj-week__label">{{ $d['today'] ? 'امروز' : $d['label'] }}</span>
                        <span class="jj-week__date">{{ $d['date'] }}</span>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>
</x-filament-widgets::widget>
