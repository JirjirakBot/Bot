{{-- The sidebar's head (both consoles): the mascot's face in a lit ring, the name, and what this panel is.
     $name / $sub come from the panel provider: «جیرجیرک / پنل مدیریت», or the shop's own name. --}}
@php($mark = \App\Support\AdminArt::url('mark'))
<div class="jj-brand" dir="rtl">
    <span class="jj-brand__mark" aria-hidden="true">
        @if ($mark)
            <img src="{{ $mark }}" alt="" width="48" height="47" decoding="async" fetchpriority="high">
        @else
            <svg viewBox="0 0 32 32" fill="none">
                <path d="M16 3.5 26 8v7.2c0 6.1-4.1 10.9-10 13.3-5.9-2.4-10-7.2-10-13.3V8l10-4.5Z" fill="currentColor" opacity=".16"/>
                <path d="m18.2 7.8-7.5 9h4.4l-1.3 7.4 7.5-9h-4.4l1.3-7.4Z" fill="currentColor"/>
            </svg>
        @endif
    </span>
    <span class="jj-brand__copy">
        <strong title="{{ $name ?? 'جیرجیرک' }}">{{ $name ?? 'جیرجیرک' }}</strong>
        <small><i aria-hidden="true"></i> {{ $sub ?? 'پنل مدیریت' }}</small>
    </span>
</div>
