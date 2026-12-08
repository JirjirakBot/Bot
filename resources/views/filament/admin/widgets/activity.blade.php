@php
    use App\Filament\Resources\AuditLogs\AuditLogResource;
    use App\Support\AdminFormat as F;
@endphp
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-clock" /> آخرین فعالیت‌های سامانه</h3>
            <a href="{{ AuditLogResource::getUrl('index') }}" class="jj-card__link">مشاهده همه</a>
        </header>
        <div class="jj-card__body">
            @if ($rows === [])
                <div class="jj-empty"><x-filament::icon icon="heroicon-o-clock" /> هنوز رخدادی ثبت نشده است.</div>
            @else
                <div class="jj-rows">
                    @foreach ($rows as $r)
                        <div class="jj-row" title="{{ $r['title'] }} — {{ $r['detail'] ?? 'سامانه' }}">
                            <span class="jj-avatar jj-tone-{{ $r['tone'] }}" aria-hidden="true"><x-filament::icon :icon="$r['icon']" /></span>
                            <span class="jj-row__main">
                                <strong>{{ $r['title'] }}</strong>
                                <small>{{ $r['detail'] ?? 'سامانه' }}@if (($r['times'] ?? 1) > 1) · {{ F::num($r['times']) }} بار @endif</small>
                            </span>
                            <span class="jj-row__side">{{ F::ago($r['at']) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
