{{--
    The foot of the sidebar (both consoles): the mascot waving out of a purple card, a promise, and
    one way forward — the panel says which (the admin: open a new shop; a shop: open its bot).
--}}
@php($art = \App\Support\AdminArt::url('sidebar'))
<div x-data x-show="$store.sidebar.isOpen" class="jj-side-card-ctn">
    <div class="jj-side-card">
        @if ($art)
            <img src="{{ $art }}" alt="" class="jj-side-card__art" width="120" height="120" loading="lazy" decoding="async">
        @endif
        <strong class="jj-side-card__title">{{ $title ?? 'جیرجیرک' }}</strong>
        <span class="jj-side-card__lead">{{ $lead ?? 'سریع‌تر، هوشمندتر، حرفه‌ای‌تر' }}</span>
        @if (! empty($ctaUrl))
            <a href="{{ $ctaUrl }}" class="jj-side-card__cta" @if (! empty($external)) target="_blank" rel="noopener" @endif>
                <x-filament::icon :icon="$ctaIcon ?? 'heroicon-m-plus'" />
                {{ $ctaLabel }}
            </a>
        @endif
    </div>
</div>
