@php
    use App\Filament\Resources\Panels\PanelResource;
    use App\Support\AdminFormat as F;

    $states = [
        'up' => ['آنلاین', 'green'],
        'slow' => ['کند', 'amber'],
        'down' => ['در دسترس نیست', 'rose'],
        'off' => ['غیرفعال', 'gray'],
    ];
@endphp
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-server-stack" /> وضعیت سرورها</h3>
            <a href="{{ PanelResource::getUrl('index') }}" class="jj-card__link">مشاهده همه</a>
        </header>
        <div class="jj-card__body">
            @if ($rows === [])
                <div class="jj-empty"><x-filament::icon icon="heroicon-o-server-stack" /> هنوز سروری ثبت نشده است.</div>
            @else
                <div class="jj-rows">
                    @foreach ($rows as $r)
                        @php([$label, $tone] = $states[$r['state']])
                        <a href="{{ PanelResource::getUrl('edit', ['record' => $r['id']]) }}" class="jj-row" title="{{ $r['name'] }}">
                            <span class="jj-avatar jj-tone-{{ $tone }}" aria-hidden="true"><x-filament::icon icon="heroicon-o-server" /></span>
                            <span class="jj-row__main">
                                <strong>{{ $r['name'] }}</strong>
                                <small title="{{ $r['latency'] !== null && $r['state'] !== 'down' ? F::num($r['latency']).' میلی‌ثانیه' : '' }}">{{ F::num($r['services']) }} سرویس فعال · <span class="jj-ltr">{{ $r['type'] }}</span></small>
                            </span>
                            <span class="jj-pill jj-tone-{{ $tone }}">{{ $label }}</span>
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
