{{--
    The header over the content column, as in the design: search on the reading side, and on the far
    side the bell (what is waiting), the theme, and who is signed in. The sidebar is its own card
    beside it — Filament's full-width topbar is switched off for this panel.
--}}
@php
    use App\Support\AdminFormat as F;

    // $waiting (what needs this person, each with a url or null) and $role come from the panel's hook.
    $user = filament()->auth()->user();
    $waiting = $user ? ($waiting ?? []) : [];
    $role ??= 'مدیر';
    $help ??= 'https://t.me/JirjirakPremium';
    $waitingCount = array_sum(array_column($waiting, 'n'));
@endphp
<header class="jj-topbar">
    <button
        type="button"
        x-data
        x-on:click="$store.sidebar.open()"
        aria-controls="fi-main-sidebar"
        aria-label="باز کردن منو"
        class="jj-icon-btn jj-topbar__menu"
    >
        <x-filament::icon icon="heroicon-o-bars-3" class="jj-icon-btn__icon" />
    </button>

    <div class="jj-topbar__search">
        @livewire(\Filament\Livewire\GlobalSearch::class)
    </div>

    @if ($user)
        <div class="jj-topbar__tools">
            <a href="{{ $help }}" target="_blank" rel="noopener" class="jj-icon-btn" aria-label="راهنما و آموزش‌ها" title="راهنما و آموزش‌ها">
                <x-filament::icon icon="heroicon-o-question-mark-circle" class="jj-icon-btn__icon" />
            </a>

            <button
                type="button"
                x-data
                x-on:click="$dispatch('theme-changed', $store.theme === 'dark' ? 'light' : 'dark')"
                x-bind:aria-label="$store.theme === 'dark' ? 'حالت روشن' : 'حالت تاریک'"
                x-bind:title="$store.theme === 'dark' ? 'حالت روشن' : 'حالت تاریک'"
                class="jj-icon-btn"
            >
                <x-filament::icon icon="heroicon-o-moon" x-show="$store.theme !== 'dark'" class="jj-icon-btn__icon" />
                <x-filament::icon icon="heroicon-o-sun" x-show="$store.theme === 'dark'" x-cloak class="jj-icon-btn__icon" />
            </button>

            <x-filament::dropdown placement="bottom-start" teleport width="xs">
                <x-slot name="trigger">
                    <button type="button" class="jj-icon-btn" aria-label="موارد نیازمند توجه" title="موارد نیازمند توجه">
                        <x-filament::icon icon="heroicon-o-bell" class="jj-icon-btn__icon" />
                        @if ($waitingCount > 0)
                            <span class="jj-icon-btn__count">{{ $waitingCount > 99 ? '۹۹+' : F::num($waitingCount) }}</span>
                        @endif
                    </button>
                </x-slot>

                <div class="jj-bell">
                    <strong class="jj-bell__title">نیازمند توجه</strong>
                    @forelse ($waiting as $i)
                        <a @if ($i['url']) href="{{ $i['url'] }}" @endif class="jj-row">
                            <span class="jj-avatar jj-tone-{{ $i['tone'] }}" aria-hidden="true"><x-filament::icon :icon="$i['icon']" /></span>
                            <span class="jj-row__main">
                                <strong>{{ F::num($i['n']) }} {{ $i['label'] }}</strong>
                                <small>{{ $i['hint'] }}</small>
                            </span>
                        </a>
                    @empty
                        <p class="jj-bell__empty">همه‌چیز مرتب است؛ کاری منتظر شما نیست.</p>
                    @endforelse
                </div>
            </x-filament::dropdown>

            <span class="jj-topbar__sep" aria-hidden="true"></span>

            <x-filament::dropdown placement="bottom-start" teleport width="2xs">
                <x-slot name="trigger">
                    <button type="button" class="jj-admin-chip" aria-label="حساب کاربری">
                        <span class="jj-admin-chip__copy">
                            <strong>{{ filament()->getUserName($user) }}</strong>
                            <small>{{ $role }}</small>
                        </span>
                        <x-filament::icon icon="heroicon-m-chevron-down" class="jj-admin-chip__chev" />
                        <span class="jj-admin-chip__avatar" aria-hidden="true">{{ mb_substr(filament()->getUserName($user) ?: 'A', 0, 1) }}</span>
                    </button>
                </x-slot>

                <x-filament::dropdown.header icon="heroicon-o-user-circle">
                    {{ $user->email ?? $user->username ?? filament()->getUserName($user) }}
                </x-filament::dropdown.header>
                <x-filament::dropdown.list>
                    <x-filament::dropdown.list.item
                        tag="form"
                        method="post"
                        :action="filament()->getLogoutUrl()"
                        icon="heroicon-o-arrow-left-start-on-rectangle"
                        color="danger"
                    >
                        خروج از حساب
                    </x-filament::dropdown.list.item>
                </x-filament::dropdown.list>
            </x-filament::dropdown>
        </div>
    @endif
</header>
