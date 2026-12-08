@php
    use App\Support\AdminFormat as F;

    $cards = [
        [
            'label' => 'درآمد ۳۰ روز', 'icon' => 'heroicon-o-wallet', 'tone' => 'rose',
            'value' => F::compact($k['revenue']['value']), 'unit' => 'تومان',
            'delta' => F::delta($k['revenue']['value'], $k['revenue']['previous']),
            'note' => 'نسبت به ۳۰ روز قبل', 'ctx' => 'نسبت به ۳۰ روز قبل', 'series' => $k['revenue']['series'], 'stroke' => '#f43f5e',
            'title' => F::money($k['revenue']['value']),
        ],
        [
            'label' => 'سفارش‌های ۳۰ روز', 'icon' => 'heroicon-o-shopping-cart', 'tone' => 'amber',
            'value' => F::num($k['orders']['value']), 'unit' => null,
            'delta' => F::delta($k['orders']['value'], $k['orders']['previous']),
            'note' => 'نسبت به ۳۰ روز قبل', 'ctx' => 'نسبت به ۳۰ روز قبل', 'series' => $k['orders']['series'], 'stroke' => '#f59e0b',
        ],
        [
            'label' => 'سرویس‌های فعال', 'icon' => 'heroicon-o-cube', 'tone' => 'green',
            'value' => F::num($k['services']['value']), 'unit' => null,
            'delta' => F::delta($k['services']['added'], $k['services']['added_previous']),
            'note' => F::num($k['services']['added']).' تازه در ۳۰ روز', 'ctx' => F::num($k['services']['added']).' سرویس تازه در ۳۰ روز', 'series' => $k['services']['series'], 'stroke' => '#22c55e',
        ],
        [
            'label' => 'کاربران', 'icon' => 'heroicon-o-users', 'tone' => 'primary',
            'value' => F::num($k['users']['value']), 'unit' => null,
            'delta' => F::delta($k['users']['added'], $k['users']['added_previous']),
            'note' => F::num($k['users']['added']).' تازه در ۳۰ روز', 'ctx' => F::num($k['users']['added']).' عضو تازه در ۳۰ روز', 'series' => $k['users']['series'], 'stroke' => '#7060f7',
        ],
    ];
@endphp
<x-filament-widgets::widget>
    <div class="jj-kpis">
        @foreach ($cards as $c)
            @php($path = F::sparkPath($c['series']))
            <article class="jj-kpi jj-tone-{{ $c['tone'] }}">
                <span class="jj-kpi__icon" aria-hidden="true"><x-filament::icon :icon="$c['icon']" /></span>
                <span class="jj-kpi__label">{{ $c['label'] }}</span>
                <strong class="jj-kpi__value" @isset($c['title']) title="{{ $c['title'] }}" @endisset>
                    {{ $c['value'] }} @if ($c['unit'])<small>{{ $c['unit'] }}</small>@endif
                </strong>
                <div class="jj-kpi__foot">
                    {{-- The change, and under it WHAT changed — «↓ ۱۰۰٪» under a total of 5,210 users is a
                         fall in sign-ups, not in users, and must say so. The context line alone for a stock. --}}
                    <span class="jj-kpi__note" title="{{ $c['ctx'] ?? $c['note'] }}">
                        @if ($c['delta'])
                            <span class="jj-delta {{ $c['delta']['up'] ? 'is-up' : 'is-down' }}">{{ $c['delta']['up'] ? '↑' : '↓' }} {{ $c['delta']['text'] }}</span>
                            <span>{{ $c['ctx'] ?? $c['note'] }}</span>
                        @else
                            <span>{{ $c['note'] }}</span>
                        @endif
                    </span>
                    @if ($path)
                        <svg class="jj-spark" viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true">
                            <path d="{{ $path }}" fill="none" stroke="{{ $c['stroke'] }}" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                        </svg>
                    @endif
                </div>
            </article>
        @endforeach
    </div>
</x-filament-widgets::widget>
