import { jsPDF } from 'jspdf';

export function reportPageSlices(height, pageHeight, breakpoints) {
    const slices = [];
    let start = 0;
    while (start < height) {
        const limit = Math.min(height, start + pageHeight);
        const end = limit === height ? limit : (breakpoints.findLast(point => point <= limit
            && point > start + pageHeight * 0.85) ?? limit);
        slices.push({ start, height: end - start });
        start = end;
    }
    return slices;
}

export function reportPdf(canvas, breakpoints) {
    const pdf = new jsPDF({ format: 'a4', compress: true });
    const margin = 10;
    const width = pdf.internal.pageSize.getWidth() - 2 * margin;
    const height = pdf.internal.pageSize.getHeight() - 2 * margin;
    const scale = width / canvas.width;
    const pageHeight = Math.max(1, Math.floor(height / scale));
    const page = canvas.ownerDocument.createElement('canvas');
    page.width = canvas.width;
    const context = page.getContext('2d');

    pdf.setProperties({ title: 'VICIdial Reports' });
    reportPageSlices(canvas.height, pageHeight, breakpoints).forEach((slice, index) => {
        if (index > 0) pdf.addPage();
        page.height = slice.height;
        context.drawImage(canvas, 0, slice.start, canvas.width, slice.height, 0, 0, page.width, page.height);
        pdf.addImage(page.toDataURL('image/jpeg', 0.92), 'JPEG', margin, margin, width, slice.height * scale);
    });

    return pdf.output('blob');
}
