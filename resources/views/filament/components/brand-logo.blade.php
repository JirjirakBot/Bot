@php
    $isReseller = ($panel ?? 'admin') === 'reseller';
@endphp

<div class="app-brand" dir="rtl">
    <span class="app-brand__mark" aria-hidden="true">
        <svg viewBox="0 0 32 32" fill="none">
            <path d="M16 3.5 26 8v7.2c0 6.1-4.1 10.9-10 13.3-5.9-2.4-10-7.2-10-13.3V8l10-4.5Z" fill="currentColor" opacity=".14"/>
            <path d="m18.2 7.8-7.5 9h4.4l-1.3 7.4 7.5-9h-4.4l1.3-7.4Z" fill="currentColor"/>
        </svg>
    </span>
    <span class="app-brand__copy">
        <strong>{{ $isReseller ? 'مرکز فروش' : 'مرکز مدیریت' }}</strong>
        <small>{{ $isReseller ? 'پنل نمایندگان' : 'کنترل هوشمند کسب‌وکار' }}</small>
    </span>
</div>
