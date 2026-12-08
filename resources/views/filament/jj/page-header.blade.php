{{--
    Every Super Admin page's header (HasJirjirakHeader), in the dashboard's family: a slim night
    banner — the hero's own picture under a deep wash — with breadcrumbs, the page's icon, title and
    line, and its buttons (Filament's header actions, unchanged); then the page's counts as cards.
--}}
@php
    $breadcrumbs = filament()->hasBreadcrumbs() ? $page->getBreadcrumbs() : [];
    $heading = $page->getHeading();
    $subheading = $page->getSubheading();
    $actions = $page->getCachedHeaderActions();
    $art = \App\Support\AdminArt::url('hero');
@endphp
<div class="jj-page-top">
    <header class="fi-header jj-page-head jj-tone-{{ $tone }}">
        @if ($art)
            <img src="{{ $art }}" alt="" class="jj-page-head__art" decoding="async" fetchpriority="high">
        @endif
        <div class="jj-page-head__main">
            @if ($breadcrumbs)
                <x-filament::breadcrumbs :breadcrumbs="$breadcrumbs" />
            @endif
            <div class="jj-page-head__title">
                @if ($icon)
                    <span class="jj-page-head__icon" aria-hidden="true"><x-filament::icon :icon="$icon" /></span>
                @endif
                <div class="jj-page-head__copy">
                    @if (filled($heading))
                        <h1 class="fi-header-heading">{{ $heading }}</h1>
                    @endif
                    @if (filled($subheading))
                        <p class="fi-header-subheading">{{ $subheading }}</p>
                    @endif
                </div>
            </div>
        </div>
        @if (collect($actions)->contains(fn ($a) => $a->isVisible()))
            <div class="fi-header-actions-ctn jj-page-head__actions">
                <x-filament::actions :actions="$actions" />
            </div>
        @endif
    </header>

    @if ($stats)
        <ul class="jj-page-kpis" style="--n: {{ count($stats) }}">
            @foreach ($stats as $s)
                <li class="jj-page-kpi jj-tone-{{ $s['tone'] ?? 'gray' }}">
                    <span class="jj-page-kpi__icon" aria-hidden="true"><x-filament::icon :icon="$s['icon'] ?? 'heroicon-o-chart-bar'" /></span>
                    <span class="jj-page-kpi__label">{{ $s['label'] }}</span>
                    <strong class="jj-page-kpi__value">{{ $s['value'] }}</strong>
                    @if (($s['share'] ?? null) !== null)
                        <span class="jj-page-kpi__share">
                            <span class="jj-page-kpi__bar"><i style="width: {{ max(2, min(100, $s['share'])) }}%"></i></span>
                            <small>{{ \App\Support\Jalali::digits((string) $s['share']) }}٪ از کل</small>
                        </span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
