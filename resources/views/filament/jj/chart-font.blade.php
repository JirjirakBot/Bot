{{--
    Charts in the panel's own typeface. Filament registers `filamentChartJsGlobalPlugins` when its
    chart module first loads, so this must be in the head, before any chart: the plugin sets
    Chart.js's default font to Vazirmatn (Persian digits, tick labels, tooltips, legends) as the
    first chart starts.
--}}
<script>
    window.filamentChartJsGlobalPlugins = window.filamentChartJsGlobalPlugins || [];
    window.filamentChartJsGlobalPlugins.push({
        id: 'jjVazirmatn',
        beforeInit(chart) {
            const defaults = chart.constructor && chart.constructor.defaults;
            if (defaults && defaults.font) {
                defaults.font.family = "Vazirmatn, Tahoma, sans-serif";
                defaults.font.size = 12;
            }
        },
        afterInit(chart) {
            // A canvas paints with whatever font is ready; redraw once Vazirmatn has arrived.
            if (document.fonts && document.fonts.status !== 'loaded') {
                document.fonts.ready.then(() => chart.update('none'));
            }
        },
    });
</script>
