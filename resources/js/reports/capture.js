import html2canvas from 'html2canvas-pro';

const maxCaptureSide = 16380;
const maxCapturePixels = 24_000_000;

export async function captureReport(report, format) {
    await document.fonts.ready;

    const width = Math.max(1280, Math.ceil(report.getBoundingClientRect().width));
    let pageBreaks = [];
    const options = {
        logging: false,
        windowWidth: width,
        scrollX: 0,
        scrollY: 0,
        onclone(clone, content) {
            const styles = clone.createElement('style');
            styles.textContent = `
                [data-report-capture] *, [data-report-capture] *::before, [data-report-capture] *::after {
                    animation: none !important;
                    transition: none !important;
                }
                [data-report-capture] .apexcharts-tooltip,
                [data-report-capture] .apexcharts-xaxistooltip,
                [data-report-capture] .apexcharts-toolbar { display: none !important; }
                [data-report-capture] .apexcharts-canvas { margin-inline: auto; }
                [data-report-capture] [data-report-export-expand] summary { display: block; }
            `;
            clone.head.append(styles);
            content.setAttribute('data-report-capture', '');
            Object.assign(content.style, {
                margin: '0',
                maxWidth: 'none',
                flex: 'none',
                width: width + 'px',
                padding: '24px',
                backgroundColor: 'var(--color-surface)',
            });
            clone.body.prepend(content);
            content.querySelectorAll('[data-report-export-expand]').forEach(detail => { detail.open = true; });

            const tables = Array.from(content.querySelectorAll('.table-scroll-wrap, .overflow-x-auto'));
            const overflow = tables.reduce((max, table) => Math.max(max, table.scrollWidth - table.clientWidth), 0);
            content.style.width = (width + overflow) + 'px';
            for (const table of tables) {
                table.scrollLeft = 0;
                table.scrollTop = 0;
                table.style.maxHeight = 'none';
                table.style.overflow = 'visible';
            }
            for (const chart of content.querySelectorAll('.apexcharts-svg')) {
                const chartCanvas = chart.closest('.apexcharts-canvas');
                const panelWidth = chartCanvas?.parentElement.clientWidth;
                const { width: chartWidth, height: chartHeight } = chart.getBoundingClientRect();
                if (panelWidth > 0 && chartWidth > panelWidth && chartHeight > 0) {
                    if (!chart.hasAttribute('viewBox')) chart.setAttribute('viewBox', `0 0 ${chartWidth} ${chartHeight}`);
                    chart.setAttribute('width', panelWidth);
                    chart.setAttribute('height', chartHeight * panelWidth / chartWidth);
                    chartCanvas.style.width = panelWidth + 'px';
                    chartCanvas.style.height = chart.getAttribute('height') + 'px';
                }
            }

            const bounds = content.getBoundingClientRect();
            options.scale = Math.min(1.5, maxCaptureSide / bounds.width, maxCaptureSide / bounds.height,
                Math.sqrt(maxCapturePixels / (bounds.width * bounds.height)));
            pageBreaks = Array.from(content.querySelectorAll('section, tr, details, .report-panel'), element => {
                const box = element.getBoundingClientRect();
                return box.height > 0 ? Math.round((box.bottom - bounds.top) * options.scale) : 0;
            }).sort((first, second) => first - second);
        },
    };

    const canvas = await html2canvas(report, options);
    if (format === 'pdf') {
        const { reportPdf } = await import('./pdf.js');
        return reportPdf(canvas, pageBreaks);
    }

    return new Promise((resolve, reject) => {
        canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('JPEG encoding failed')), 'image/jpeg', 0.92);
    });
}
