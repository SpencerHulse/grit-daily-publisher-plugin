// Load the PDF engine and embedded Roboto fonts only for an export.
import './vendor/pdfmake/pdfmake.min.js';
import './vendor/pdfmake/vfs_fonts.js';

const blue = '#1b35f5', muted = '#465976';
const label = text => ({text, color: muted, fontSize: 9, bold: true});
const metric = (value, title) => ({
    stack: [{text: String(value), fontSize: 24, color: blue, bold: true}, label(title)],
    margin: [0, 10, 0, 18],
});

export function download(data) {
    const rows = data.placements.map(({title, outlet, url, date, scheduled}, i) => [
        {text: String(i + 1), color: muted},
        {stack: [
            {text: title, link: url || undefined, bold: true, fontSize: 11},
            scheduled ? {...label("Scheduled"), color: blue, margin: [0, 4, 0, 0]} : {text: url.replace(/.{48}(?=.)/gu, "$&\u200b"), link: url, color: blue, fontSize: 8, margin: [0, 4, 0, 0]},
        ]},
        {text: outlet},
        {text: date.replace(' · ', '\n'), color: muted},
    ]);
    const doc = {
        info: {title: data.name + ' | Publication report'},
        pageSize: 'LETTER', pageMargins: [40, 60, 40, 48],
        defaultStyle: {fontSize: 10, color: '#18263a'},
        header: {columns: [
            {text: 'GRIT DAILY   /   PUBLICATION REPORT', bold: true, color: blue, characterSpacing: 1},
            {text: 'Generated ' + data.generated, alignment: 'right', color: muted},
        ], margin: [40, 26]},
        footer: (page, count) => ({columns: [
            label('Publication dates in Eastern time'),
            {...label(page + '   /   ' + count), alignment: 'right'},
        ], margin: [40, 16]}),
        content: [
            {text: data.name, bold: true, fontSize: 21},
            {columns: [
                metric(data.articles, 'Total articles'),
                metric(data.published, 'Articles published'),
                metric(rows.length - data.scheduled, 'Live placements'),
                metric(data.scheduled, 'Scheduled placements'),
                metric(data.outlets, 'Outlets'),
            ]},
            ...(data.partial ? [{text: 'Interim report · Only confirmed published and scheduled placements are included.', margin: [0, 0, 0, 12]}] : []),
            {table: {
                headerRows: 1, dontBreakRows: true, widths: [25, '*', 98, 82],
                body: [['#', 'ARTICLE  /  LIVE LINK', 'OUTLET', 'DATE (ET)'].map(label), ...rows],
            }, layout: {
                vLineWidth: () => 0, hLineWidth: i => i === 1 ? 1.5 : 0.5,
                hLineColor: i => i === 1 ? blue : '#d5deed',
                fillColor: i => i === 0 ? '#eef2f8' : null,
                paddingTop: () => 8, paddingBottom: () => 8,
            }},
        ],
    };
    const name = data.name.replace(/[^a-z0-9_-]+/gi, '-').slice(0, 100);
    return new Promise(resolve => window.pdfMake.createPdf(doc).download(name + '-report.pdf', resolve));
}
