{{-- Filament's chart widget with the range as pills. Copied from filament/widgets chart-widget.blade.php (v5.10); only the filter slot differs. --}}
@php
    use Filament\Support\Facades\FilamentAsset;
    use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
    use Filament\Widgets\View\Components\ChartWidgetComponent;
    use Illuminate\Contracts\Support\Htmlable;

    $color = $this->getColor();
    $heading = $this->getHeading();
    $description = $this->getDescription();
    $filters = $this->getFilters();
    $isCollapsible = $this->isCollapsible();
    $type = $this->getType();
    $maxHeight = $this->getMaxHeight();
    $hasMaxHeight = filled($maxHeight) && $maxHeight !== '100%';
    $isEmpty = $this->isEmpty();
    $chartAssistiveContent = $isEmpty ? null : $this->getChartAssistiveContent();
    $hasChartAssistiveContent = is_string($chartAssistiveContent)
        ? filled($chartAssistiveContent)
        : ($chartAssistiveContent !== null);

    // The chart paints onto a `<canvas>`, which exposes no internal structure, so build an accessible
    // name from the widget's heading and description for the surrounding `role="img"` element.
    $chartAccessibleLabel = trim(implode('. ', array_filter([
        $heading instanceof Htmlable ? strip_tags($heading->toHtml()) : $heading,
        $description instanceof Htmlable ? strip_tags($description->toHtml()) : $description,
    ], fn ($value): bool => filled($value))));
@endphp

<x-filament-widgets::widget class="fi-wi-chart jj-chart">
    <x-filament::section
        :description="$description"
        :heading="$heading"
        :collapsible="$isCollapsible"
    >
        @if ($filters)
            {{-- Pills, not a dropdown: every range in sight, one tap each (as in the design reference). --}}
            <x-slot name="afterHeader">
                <div class="jj-seg" role="tablist" aria-label="بازهٔ نمودار">
                    @foreach ($filters as $value => $label)
                        <button
                            type="button"
                            role="tab"
                            wire:click="$set('filter', @js((string) $value))"
                            aria-selected="{{ (string) $this->filter === (string) $value ? 'true' : 'false' }}"
                            @class(['jj-seg__item', 'is-active' => (string) $this->filter === (string) $value])
                        >{{ $label }}</button>
                    @endforeach
                </div>
            </x-slot>
        @endif

        <div
            @if ($pollingInterval = $this->getPollingInterval())
                wire:poll.{{ $pollingInterval }}="updateChartData"
            @endif
            @if ($isEmpty)
                style="display: none"
            @endif
        >
            <div
                class="fi-wi-chart-image"
                @if (filled($chartAccessibleLabel))
                    role="img"
                    aria-label="{{ $chartAccessibleLabel }}"
                @endif
            >
                <div
                    x-load
                    x-load-src="{{ FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
                    wire:ignore
                    data-chart-type="{{ $type }}"
                    x-data="chart({
                                cachedData: @js($this->getCachedData()),
                                options: @js($this->getOptions()),
                                type: @js($type),
                            })"
                    {{
                        (new FilamentComponentAttributeBag)
                            ->color(ChartWidgetComponent::class, $color)
                            ->class([
                                'fi-wi-chart-frame',
                                'fi-wi-chart-canvas-ctn',
                                'fi-wi-chart-frame-no-aspect-ratio' => $hasMaxHeight,
                            ])
                    }}
                >
                    <canvas
                        x-ref="canvas"
                        aria-hidden="true"
                        @style([
                            'width: 100%',
                            'height: 100%; max-height: 100%' => ! $hasMaxHeight,
                            ('max-height: ' . e($maxHeight)) => $hasMaxHeight,
                        ])
                    ></canvas>

                    {{--
                        Chart.js paints the chart onto the canvas, where a stylesheet cannot reach it. These empty
                        elements carry the colors it should use, so that a theme can set them with an ordinary
                        `color` declaration and they follow light and dark mode like any other element.
                    --}}
                    <span
                        aria-hidden="true"
                        x-ref="backgroundColorElement"
                        class="fi-wi-chart-bg-color"
                    ></span>

                    <span
                        aria-hidden="true"
                        x-ref="borderColorElement"
                        class="fi-wi-chart-border-color"
                    ></span>

                    <span
                        aria-hidden="true"
                        x-ref="gridColorElement"
                        class="fi-wi-chart-grid-color"
                    ></span>

                    <span
                        aria-hidden="true"
                        x-ref="textColorElement"
                        class="fi-wi-chart-text-color"
                    ></span>

                    <span
                        aria-hidden="true"
                        x-ref="tooltipBackgroundColorElement"
                        class="fi-wi-chart-tooltip-bg-color"
                    ></span>

                    <span
                        aria-hidden="true"
                        x-ref="tooltipTextColorElement"
                        class="fi-wi-chart-tooltip-text-color"
                    ></span>

                    <span
                        aria-hidden="true"
                        x-ref="tooltipBorderColorElement"
                        class="fi-wi-chart-tooltip-border-color"
                    ></span>
                </div>
            </div>

            @if ($hasChartAssistiveContent)
                <div class="fi-wi-chart-assistive-content fi-sr-only">
                    @if (is_string($chartAssistiveContent))
                        <p>{{ $chartAssistiveContent }}</p>
                    @else
                        {{ $chartAssistiveContent }}
                    @endif
                </div>
            @endif
        </div>

        @if ($isEmpty)
            @if ($emptyState = $this->getEmptyState())
                {{ $emptyState }}
            @else
                <div
                    @class([
                        'fi-wi-chart-frame',
                        'fi-wi-chart-frame-no-aspect-ratio' => $hasMaxHeight,
                    ])
                    @style([
                        ('min-height: ' . e($maxHeight)) => $hasMaxHeight,
                    ])
                >
                    <x-filament::empty-state
                        :contained="false"
                        :description="$this->getEmptyStateDescription()"
                        :heading="$this->getEmptyStateHeading()"
                        :icon="$this->getEmptyStateIcon()"
                        icon-color="gray"
                    >
                        @if ($emptyStateActions = $this->getEmptyStateActions())
                            <x-slot name="footer">
                                <x-filament::actions
                                    :actions="$emptyStateActions"
                                    alignment="center"
                                />
                            </x-slot>
                        @endif
                    </x-filament::empty-state>
                </div>
            @endif
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
