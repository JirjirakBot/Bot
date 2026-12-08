@php
    use App\Filament\Resources\Orders\OrderResource;
    use App\Support\AdminFormat as F;

    $states = [
        'paid' => ['پرداخت شد', 'green'], 'active' => ['فعال', 'green'], 'provisioning' => ['در حال ساخت', 'sky'],
        'pending' => ['در انتظار', 'amber'], 'failed' => ['ناموفق', 'rose'], 'canceled' => ['لغو شد', 'gray'], 'refunded' => ['برگشت وجه', 'gray'],
    ];
    $types = ['new' => 'خرید', 'renew' => 'تمدید', 'topup' => 'افزایش حجم'];
@endphp
<x-filament-widgets::widget>
    <section class="jj-card" style="height: 100%">
        <header class="jj-card__head">
            <h3 class="jj-card__title"><x-filament::icon icon="heroicon-o-shopping-cart" /> آخرین فروش‌ها</h3>
            <a href="{{ OrderResource::getUrl('index', ['activeTab' => 'sales']) }}" class="jj-card__link">مشاهده همه</a>
        </header>
        <div class="jj-card__body jj-table-scroll">
            @if ($rows === [])
                <div class="jj-empty"><x-filament::icon icon="heroicon-o-shopping-cart" /> هنوز فروشی ثبت نشده است.</div>
            @else
                <table class="jj-table">
                    <thead>
                        <tr><th>#</th><th>کاربر</th><th>محصول</th><th>وضعیت</th><th>زمان</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $r)
                            @php([$label, $tone] = $states[$r['status']] ?? [$r['status'], 'gray'])
                            <tr>
                                <td class="jj-num jj-muted">
                                    <a href="{{ OrderResource::getUrl('index', ['search' => (string) $r['tracking']]) }}" class="hover:underline" title="{{ $r['tracking'] }}">#{{ \App\Support\Jalali::digits((string) $r['id']) }}</a>
                                </td>
                                <td>
                                    <span class="jj-cell-who" title="{{ $r['customer'] }} · {{ $r['tenant'] }}">
                                        <span class="jj-avatar jj-avatar--sm jj-tone-primary" aria-hidden="true">{{ mb_substr($r['customer'], 0, 1) }}</span>
                                        {{ \Illuminate\Support\Str::limit($r['customer'], 18) }}
                                    </span>
                                </td>
                                <td title="{{ F::money($r['amount']) }}">{{ $types[$r['type']] ?? $r['type'] }}{{ $r['plan'] ? ' · '.\Illuminate\Support\Str::limit($r['plan'], 16) : '' }}</td>
                                <td><span class="jj-pill jj-tone-{{ $tone }}">{{ $label }}</span></td>
                                <td class="jj-muted">{{ F::ago($r['at']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
