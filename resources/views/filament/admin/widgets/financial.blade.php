{{-- «سلامت مالی»: three figures of the month, each a tile with its own colour (FinancialStatsWidget). --}}
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <div>
                <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-heart" /> سلامت مالی</h3>
                <p class="jj-card__sub">ماه جاری (شمسی) و کیفیت درآمد تکرارشونده</p>
            </div>
        </header>
        <div class="jj-card__body">
            <ul class="jj-fin">
                @foreach ($tiles as $t)
                    <li class="jj-fin__tile jj-tone-{{ $t['tone'] }}">
                        <span class="jj-fin__icon" aria-hidden="true"><x-filament::icon :icon="$t['icon']" /></span>
                        <span class="jj-fin__label">{{ $t['label'] }}</span>
                        <strong class="jj-fin__value">{{ $t['value'] }}</strong>
                        <span @class(['jj-fin__hint', 'is-up' => $t['trend'] === 'up', 'is-down' => $t['trend'] === 'down'])>
                            @if ($t['trend'] === 'up') ↑ @elseif ($t['trend'] === 'down') ↓ @endif
                            {{ $t['hint'] }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>
</x-filament-widgets::widget>
