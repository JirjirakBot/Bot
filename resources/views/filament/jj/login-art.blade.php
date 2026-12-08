{{-- The sign-in card's crown: the night-village picture across its top edge, when the file exists.
     The brand and the title follow under it (Filament's own header), so the picture carries no
     caption of its own — the name is said once. --}}
@if ($art = \App\Support\AdminArt::url('login'))
    <figure class="jj-login-art" aria-hidden="true">
        <img src="{{ $art }}" alt="" width="1448" height="1086" fetchpriority="high" decoding="async">
    </figure>
@endif
