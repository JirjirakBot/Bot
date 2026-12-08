{{-- Collapsed sidebar: the mascot's face stands in for the brand, and opens the menu again. --}}
@php($mark = \App\Support\AdminArt::url('mark'))
<button
    type="button"
    x-data
    x-cloak
    x-show="! $store.sidebar.isOpen"
    x-on:click="$store.sidebar.open()"
    aria-controls="fi-main-sidebar"
    aria-label="باز کردن منو"
    title="باز کردن منو"
    class="jj-brand__mark jj-brand__mark--solo"
>
    @if ($mark)
        <img src="{{ $mark }}" alt="" width="48" height="47" decoding="async">
    @else
        <x-filament::icon icon="heroicon-o-bars-3" />
    @endif
</button>
