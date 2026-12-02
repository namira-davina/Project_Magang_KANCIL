/*
 * Ekspor laporan KANCIL SAPA ke Excel (ExcelJS) dan PDF (jsPDF + autoTable).
 * Semua data dibaca dari window.KANCIL_LAPORAN.export (disusun server oleh App\Services\ReportExport).
 */
(function () {
    'use strict';

    const config = window.KANCIL_LAPORAN || {};
    const x = config.export;
    if (!x) return;

    const NAVY = '0B1A30';
    const NAVY_RGB = [11, 26, 48];
    const GOLD = 'C9A227';
    const GOLD_RGB = [201, 162, 39];
    const ZEBRA = 'F4F7FB';
    const BORDER = 'D5DDE8';
    const SOFT = 'E6EEF8';
    const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    const fileBase = 'Laporan-KANCIL-SAPA-' + String(x.meta.periodLabel).replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '');

    // ---------- util ----------

    /** Waktu sekarang dalam WIB, mis. "Rabu, 2 Desember 2026, 14:31:12 WIB". */
    function nowWib() {
        const parts = {};
        new Intl.DateTimeFormat('id-ID', {
            timeZone: x.meta.timezone || 'Asia/Jakarta',
            weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
            hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
        }).formatToParts(new Date()).forEach(function (p) { parts[p.type] = p.value; });

        return `${parts.weekday}, ${parts.day} ${parts.month} ${parts.year}, ${parts.hour}:${parts.minute}:${parts.second} WIB`;
    }

    function pctText(value) {
        return value === null || value === undefined ? '-' : value.toFixed(1).replace('.', ',') + '%';
    }

    function numText(value) {
        return Number(value).toLocaleString('id-ID');
    }

    function filtersText() {
        return x.filters.map(function (f) { return f[0] + ': ' + f[1]; }).join('; ');
    }

    function download(blob, name) {
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = name;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1500);
    }

    function chartImage() {
        const canvas = document.getElementById('laporanBarChartCanvas');
        if (!canvas || !canvas.width || !canvas.height) return null;

        try {
            return { data: canvas.toDataURL('image/png'), ratio: canvas.height / canvas.width };
        } catch (e) {
            return null;
        }
    }

    // ---------- Excel ----------

    const thin = { style: 'thin', color: { argb: 'FF' + BORDER } };
    const allBorders = { top: thin, left: thin, bottom: thin, right: thin };

    /** Judul, instansi, periode, dan waktu cetak di bagian atas sheet. Mengembalikan baris kosong berikutnya. */
    function sheetHeader(ws, title, lastCol, printedAt) {
        const span = (row) => ws.mergeCells(row, 1, row, lastCol);

        span(1);
        const t = ws.getCell(1, 1);
        t.value = title.toUpperCase();
        t.font = { name: 'Calibri', size: 15, bold: true, color: { argb: 'FFFFFFFF' } };
        t.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + NAVY } };
        t.alignment = { vertical: 'middle', horizontal: 'left', indent: 1 };
        ws.getRow(1).height = 30;

        span(2);
        const inst = ws.getCell(2, 1);
        inst.value = x.meta.institution + '  |  Periode: ' + x.meta.periodLabel + ' (' + x.meta.rangeLabel + ')';
        inst.font = { name: 'Calibri', size: 10, bold: true, color: { argb: 'FF' + NAVY } };
        inst.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + SOFT } };
        inst.alignment = { vertical: 'middle', horizontal: 'left', indent: 1 };
        ws.getRow(2).height = 20;

        span(3);
        const meta = ws.getCell(3, 1);
        meta.value = 'Dicetak: ' + printedAt + '  |  Oleh: ' + x.meta.generatedBy;
        meta.font = { name: 'Calibri', size: 9, italic: true, color: { argb: 'FF64748B' } };
        meta.alignment = { vertical: 'middle', horizontal: 'left', indent: 1 };

        return 5;
    }

    function sectionTitle(ws, row, text, lastCol) {
        ws.mergeCells(row, 1, row, lastCol);
        const c = ws.getCell(row, 1);
        c.value = text.toUpperCase();
        c.font = { name: 'Calibri', size: 10, bold: true, color: { argb: 'FF' + NAVY } };
        c.border = { bottom: { style: 'medium', color: { argb: 'FF' + GOLD } } };
        c.alignment = { vertical: 'middle' };
        ws.getRow(row).height = 20;
    }

    /**
     * Tabel berformat. kinds: 'text' | 'int' | 'pct' | 'center' per kolom (pct = persen 0-100 atau null).
     * Mengembalikan baris kosong berikutnya.
     */
    function table(ws, startRow, headers, rows, kinds, options) {
        const opts = options || {};
        const head = ws.getRow(startRow);

        headers.forEach(function (h, i) {
            const c = head.getCell(i + 1);
            c.value = h;
            c.font = { name: 'Calibri', size: 10, bold: true, color: { argb: 'FFFFFFFF' } };
            c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + NAVY } };
            c.alignment = { vertical: 'middle', horizontal: kinds[i] === 'text' ? 'left' : 'center', wrapText: true };
            c.border = allBorders;
        });
        head.height = 22;

        if (!rows.length) {
            const r = startRow + 1;
            ws.mergeCells(r, 1, r, headers.length);
            const c = ws.getCell(r, 1);
            c.value = opts.empty || 'Tidak ada data pada periode ini.';
            c.font = { name: 'Calibri', size: 10, italic: true, color: { argb: 'FF64748B' } };
            c.alignment = { horizontal: 'center', vertical: 'middle' };
            c.border = allBorders;

            return r + 2;
        }

        rows.forEach(function (values, ri) {
            const row = ws.getRow(startRow + 1 + ri);
            const strong = opts.strongRows && opts.strongRows.includes(ri);
            const highlight = opts.highlightRows && opts.highlightRows.includes(ri);

            values.forEach(function (v, ci) {
                const c = row.getCell(ci + 1);
                const kind = kinds[ci];

                if (kind === 'pct') {
                    if (v === null || v === undefined) {
                        c.value = '-';
                        c.alignment = { horizontal: 'center', vertical: 'middle' };
                    } else {
                        c.value = v / 100;
                        c.numFmt = '0.0%';
                        c.alignment = { horizontal: 'right', vertical: 'middle' };
                    }
                } else if (kind === 'int') {
                    c.value = v;
                    c.numFmt = '#,##0';
                    c.alignment = { horizontal: 'right', vertical: 'middle' };
                } else {
                    c.value = v;
                    c.alignment = { horizontal: kind === 'center' ? 'center' : 'left', vertical: 'middle', wrapText: true };
                }

                c.font = { name: 'Calibri', size: 10, bold: !!strong || !!highlight };
                c.border = allBorders;
                if (highlight) {
                    c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + SOFT } };
                } else if (ri % 2 === 1) {
                    c.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + ZEBRA } };
                }
            });
        });

        return startRow + rows.length + 2;
    }

    function setup(ws, widths, orientation, freezeRow, printedAt) {
        ws.columns = widths.map(function (w) { return { width: w }; });
        ws.views = [{ showGridLines: false, state: freezeRow ? 'frozen' : 'normal', ySplit: freezeRow || 0 }];
        ws.pageSetup = {
            paperSize: 9, orientation: orientation, fitToPage: true, fitToWidth: 1, fitToHeight: 0,
            margins: { left: 0.5, right: 0.5, top: 0.6, bottom: 0.7, header: 0.3, footer: 0.3 },
            horizontalCentered: true,
        };
        ws.headerFooter = {
            oddFooter: '&L&8Dicetak ' + printedAt + ' oleh ' + x.meta.generatedBy + '&C&8KANCIL SAPA&R&8Halaman &P dari &N',
        };
    }

    async function buildWorkbook() {
        const printedAt = nowWib();
        const wb = new ExcelJS.Workbook();
        wb.creator = 'KANCIL SAPA';
        wb.lastModifiedBy = x.meta.generatedBy;
        wb.title = x.meta.title;
        wb.subject = x.meta.periodType + ' ' + x.meta.periodLabel;
        wb.company = x.meta.institution;
        wb.created = new Date();

        // 1. Ringkasan
        const sum = wb.addWorksheet('Ringkasan');
        setup(sum, [38, 18, 16, 70], 'portrait', 0, printedAt);
        let r = sheetHeader(sum, x.meta.title, 4, printedAt);

        sectionTitle(sum, r, 'Informasi laporan', 4);
        r++;
        [
            ['Jenis laporan', x.meta.periodType],
            ['Periode', x.meta.periodLabel],
            ['Rentang tanggal', x.meta.rangeLabel],
            ['Filter yang diterapkan', filtersText()],
            ['Jam layanan (acuan di luar jam kerja)', x.meta.serviceHours + '; libur nasional dan cuti bersama dianggap tutup'],
            ['Dicetak pada', printedAt],
            ['Dicetak oleh', x.meta.generatedBy],
            ['Sumber data', 'Dashboard KANCIL SAPA (percakapan WhatsApp, eskalasi, pengaduan, antrean petugas)'],
        ].forEach(function (pair) {
            const a = sum.getCell(r, 1);
            a.value = pair[0];
            a.font = { name: 'Calibri', size: 10, bold: true, color: { argb: 'FF' + NAVY } };
            a.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF' + ZEBRA } };
            a.border = allBorders;
            a.alignment = { vertical: 'middle', wrapText: true };
            sum.mergeCells(r, 2, r, 4);
            const b = sum.getCell(r, 2);
            b.value = pair[1];
            b.font = { name: 'Calibri', size: 10 };
            b.border = allBorders;
            b.alignment = { vertical: 'middle', wrapText: true };
            r++;
        });

        r++;
        sectionTitle(sum, r, 'Indikator utama', 4);
        r = table(sum, r + 1, ['Indikator', 'Nilai', 'Persentase', 'Keterangan'], x.kpi, ['text', 'int', 'pct', 'text']);

        sectionTitle(sum, r, 'Catatan', 4);
        r++;
        [
            '1. Persentase dibulatkan satu desimal; tanda "-" berarti dasar perhitungan 0.',
            '2. "Terjawab Otomatis" = jawaban bot dari FAQ ditambah seluruh jawaban AI; persentasenya terhadap seluruh jawaban (otomatis + petugas).',
            '3. "Dijawab di Luar Jam Kerja" dihitung menurut waktu jawaban dikirim; pesan gagal kirim tidak dihitung.',
            '4. Daftar hari libur nasional/cuti bersama mengikuti konfigurasi sistem (saat ini 2026-2027).',
        ].forEach(function (line) {
            sum.mergeCells(r, 1, r, 4);
            const c = sum.getCell(r, 1);
            c.value = line;
            c.font = { name: 'Calibri', size: 9, italic: true, color: { argb: 'FF64748B' } };
            c.alignment = { wrapText: true, vertical: 'top' };
            r++;
        });

        // 2. Luar Jam Kerja
        const out = wb.addWorksheet('Luar Jam Kerja');
        setup(out, [56, 20], 'portrait', 0, printedAt);
        r = sheetHeader(out, 'Rekap Jawaban di Luar Jam Kerja', 2, printedAt);
        const outRows = x.luarJam.map(function (row) { return [row[0], row[1]]; });
        out.mergeCells(r, 1, r, 2);
        out.getCell(r, 1).value = 'Jam layanan: ' + x.meta.serviceHours + '. Di luar itu, akhir pekan, dan hari libur = tutup.';
        out.getCell(r, 1).font = { name: 'Calibri', size: 9, italic: true, color: { argb: 'FF64748B' } };
        r = table(out, r + 2, ['Indikator', 'Nilai'], outRows, ['text', 'int'], { strongRows: [2] });
        sectionTitle(out, r, 'Persentase', 2);
        table(out, r + 1, ['Indikator', 'Persentase'], [['Jawaban di luar jam kerja terhadap seluruh jawaban terkirim', x.luarJamPersen]], ['text', 'pct']);

        // 3. Pertanyaan populer
        const totalQuestions = x.kpi[0][1];
        const faq = wb.addWorksheet('Pertanyaan Populer');
        setup(faq, [6, 14, 70, 24, 12, 14], 'landscape', 0, printedAt);
        r = sheetHeader(faq, 'Daftar Pertanyaan Paling Sering Ditanyakan', 6, printedAt);
        faq.views = [{ showGridLines: false, state: 'frozen', ySplit: r }];
        table(faq, r, ['No', 'Kode FAQ', 'Pertanyaan', 'Kategori', 'Jumlah', '% dari Total Pertanyaan'],
            x.faq.map(function (row, i) {
                return [i + 1, row[0], row[1], row[2], row[3], totalQuestions > 0 ? Math.round(row[3] / totalQuestions * 1000) / 10 : null];
            }),
            ['center', 'center', 'text', 'text', 'int', 'pct'],
            { empty: 'Belum ada pertanyaan pada periode ini.' });

        // 4. Eskalasi
        const esc = wb.addWorksheet('Eskalasi per Kode');
        setup(esc, [10, 62, 20, 12, 16], 'landscape', 0, printedAt);
        r = sheetHeader(esc, 'Rekap Eskalasi per Kode', 5, printedAt);
        esc.views = [{ showGridLines: false, state: 'frozen', ySplit: r }];
        const escTotal = x.eskalasi.filter(function (row) { return row[0] !== 'B0'; }).reduce(function (n, row) { return n + row[3]; }, 0);
        const escRows = x.eskalasi.map(function (row) {
            return [row[0], row[1], row[2], row[3], row[0] === 'B0' || escTotal === 0 ? null : Math.round(row[3] / escTotal * 1000) / 10];
        });
        escRows.push(['', 'Total eskalasi (tidak termasuk B0: pengaduan batal/terputus)', '', escTotal, escTotal > 0 ? 100 : null]);
        table(esc, r, ['Kode', 'Keterangan', 'Prioritas', 'Jumlah', '% dari Total Eskalasi'], escRows,
            ['center', 'text', 'center', 'int', 'pct'], { strongRows: [escRows.length - 1] });

        // 5. Pengaduan
        const cmp = wb.addWorksheet('Pengaduan');
        setup(cmp, [58, 16, 16], 'portrait', 0, printedAt);
        r = sheetHeader(cmp, 'Rekap Pengaduan', 3, printedAt);
        cmp.views = [{ showGridLines: false, state: 'frozen', ySplit: r }];
        table(cmp, r, ['Indikator', 'Jumlah', 'Persentase'], x.pengaduan, ['text', 'int', 'pct']);

        // 6. Antrean petugas
        const que = wb.addWorksheet('Antrean Petugas');
        setup(que, [58, 28], 'portrait', 0, printedAt);
        r = sheetHeader(que, 'Rekap Antrean Tiket Petugas', 2, printedAt);
        que.views = [{ showGridLines: false, state: 'frozen', ySplit: r }];
        table(que, r, ['Indikator', 'Nilai'], x.antrean, ['text', 'center']);

        // 7. Tren bulanan
        const trend = wb.addWorksheet('Tren Bulanan');
        setup(trend, [18, 22, 20, 4, 14, 14, 14, 14, 14, 14], 'landscape', 0, printedAt);
        r = sheetHeader(trend, 'Tren Pertanyaan per Bulan (Tahun ' + x.tren.year + ')', 3, printedAt);
        const yearTotal = x.tren.values.reduce(function (n, v) { return n + v; }, 0);
        const trendRows = x.tren.labels.map(function (label, i) {
            return [label, x.tren.values[i], yearTotal > 0 ? Math.round(x.tren.values[i] / yearTotal * 1000) / 10 : null];
        });
        trendRows.push(['Total', yearTotal, yearTotal > 0 ? 100 : null]);
        table(trend, r, ['Bulan', 'Jumlah Pertanyaan', '% dari Total Tahun'], trendRows, ['text', 'int', 'pct'], {
            highlightRows: x.tren.selected >= 0 ? [x.tren.selected] : [],
            strongRows: [trendRows.length - 1],
        });

        const img = chartImage();
        if (img) {
            const id = wb.addImage({ base64: img.data, extension: 'png' });
            trend.addImage(id, { tl: { col: 4, row: r - 1 }, ext: { width: 560, height: Math.round(560 * img.ratio) } });
        }

        return wb.xlsx.writeBuffer();
    }

    async function exportExcel() {
        if (typeof ExcelJS === 'undefined') {
            alert('Pustaka Excel gagal dimuat. Periksa koneksi internet lalu muat ulang halaman.');
            return;
        }

        const buffer = await buildWorkbook();
        download(new Blob([buffer], { type: MIME_XLSX }), fileBase + '.xlsx');
    }

    // ---------- PDF ----------

    function exportPdf() {
        if (!window.jspdf || typeof window.jspdf.jsPDF !== 'function') {
            alert('Pustaka PDF gagal dimuat. Periksa koneksi internet lalu muat ulang halaman.');
            return;
        }

        const printedAt = nowWib();
        const doc = new window.jspdf.jsPDF('p', 'mm', 'a4');
        if (typeof doc.autoTable !== 'function') {
            alert('Pustaka tabel PDF gagal dimuat. Muat ulang halaman.');
            return;
        }

        const page = { w: doc.internal.pageSize.getWidth(), h: doc.internal.pageSize.getHeight() };
        const margin = { left: 14, right: 14, top: 20, bottom: 18 };
        const common = {
            margin: margin,
            styles: { font: 'helvetica', fontSize: 8.5, cellPadding: 2, lineColor: [213, 221, 232], lineWidth: 0.1, textColor: [30, 41, 59] },
            headStyles: { fillColor: NAVY_RGB, textColor: 255, fontStyle: 'bold', halign: 'center' },
            alternateRowStyles: { fillColor: [244, 247, 251] },
            theme: 'grid',
        };

        // Kepala halaman pertama.
        doc.setFillColor(...NAVY_RGB);
        doc.rect(0, 0, page.w, 34, 'F');
        doc.setFillColor(...GOLD_RGB);
        doc.rect(0, 34, page.w, 1.2, 'F');
        doc.setTextColor(255, 255, 255);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(9);
        doc.text('KANCIL SAPA', margin.left, 11);
        doc.setFontSize(17);
        doc.text(config.periodTitle ? config.periodTitle.toUpperCase() : x.meta.title.toUpperCase(), margin.left, 20);
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(9.5);
        doc.text(x.meta.institution, margin.left, 27);
        doc.text('Periode: ' + x.meta.periodLabel, page.w - margin.right, 27, { align: 'right' });

        // Informasi laporan.
        doc.autoTable({
            ...common,
            startY: 41,
            theme: 'plain',
            body: [
                ['Jenis laporan', x.meta.periodType],
                ['Periode', x.meta.periodLabel],
                ['Rentang tanggal', x.meta.rangeLabel],
                ['Filter yang diterapkan', filtersText()],
                ['Jam layanan', x.meta.serviceHours],
                ['Dicetak pada', printedAt],
                ['Dicetak oleh', x.meta.generatedBy],
            ],
            styles: { ...common.styles, cellPadding: { top: 1.1, bottom: 1.1, left: 2, right: 2 } },
            columnStyles: { 0: { cellWidth: 40, fontStyle: 'bold', textColor: NAVY_RGB }, 1: { cellWidth: 'auto' } },
            didDrawPage: pageHeader,
        });

        function pageHeader(hook) {
            if (hook.pageNumber < 2) return;
            doc.setFont('helvetica', 'normal');
            doc.setFontSize(8);
            doc.setTextColor(100, 116, 139);
            doc.text(x.meta.title + '  |  ' + x.meta.periodLabel, margin.left, 11);
            doc.setDrawColor(...GOLD_RGB);
            doc.setLineWidth(0.4);
            doc.line(margin.left, 13, page.w - margin.right, 13);
        }

        let y = doc.lastAutoTable.finalY + 8;

        function section(title, minSpace) {
            if (y + (minSpace || 40) > page.h - margin.bottom) {
                doc.addPage();
                y = margin.top;
            }
            doc.setFont('helvetica', 'bold');
            doc.setFontSize(10.5);
            doc.setTextColor(...NAVY_RGB);
            doc.text(title.toUpperCase(), margin.left, y);
            doc.setDrawColor(...GOLD_RGB);
            doc.setLineWidth(0.5);
            doc.line(margin.left, y + 1.6, page.w - margin.right, y + 1.6);
            y += 5;
        }

        function block(title, head, body, columnStyles, extra) {
            section(title);
            doc.autoTable({
                ...common,
                startY: y,
                head: [head],
                body: body.length ? body : [[{ content: 'Tidak ada data pada periode ini.', colSpan: head.length, styles: { halign: 'center', fontStyle: 'italic', textColor: [100, 116, 139] } }]],
                columnStyles: columnStyles || {},
                didDrawPage: pageHeader,
                ...(extra || {}),
            });
            y = doc.lastAutoTable.finalY + 8;
        }

        const right = { halign: 'right' };
        const center = { halign: 'center' };

        block('Indikator utama', ['Indikator', 'Nilai', 'Persentase', 'Keterangan'],
            x.kpi.map(function (k) { return [k[0], numText(k[1]), pctText(k[2]), k[3]]; }),
            { 1: { ...right, cellWidth: 20 }, 2: { ...center, cellWidth: 24 }, 3: { cellWidth: 'auto' } });

        block('Rekap jawaban di luar jam kerja', ['Indikator', 'Nilai'],
            x.luarJam.map(function (row) { return [row[0], numText(row[1])]; }).concat([['Persentase terhadap seluruh jawaban terkirim', pctText(x.luarJamPersen)]]),
            { 1: { ...right, cellWidth: 30 } });

        const totalQuestions = x.kpi[0][1];
        block('Pertanyaan paling sering ditanyakan', ['No', 'Kode', 'Pertanyaan', 'Kategori', 'Jumlah', '% Total'],
            x.faq.map(function (row, i) {
                return [i + 1, row[0], row[1], row[2], numText(row[3]), totalQuestions > 0 ? pctText(Math.round(row[3] / totalQuestions * 1000) / 10) : '-'];
            }),
            { 0: { ...center, cellWidth: 10 }, 1: { ...center, cellWidth: 20 }, 4: { ...right, cellWidth: 16 }, 5: { ...right, cellWidth: 16 } });

        const escTotal = x.eskalasi.filter(function (row) { return row[0] !== 'B0'; }).reduce(function (n, row) { return n + row[3]; }, 0);
        block('Rekap eskalasi per kode', ['Kode', 'Keterangan', 'Prioritas', 'Jumlah', '% Eskalasi'],
            x.eskalasi.map(function (row) {
                return [row[0], row[1], row[2], numText(row[3]), row[0] === 'B0' || escTotal === 0 ? '-' : pctText(Math.round(row[3] / escTotal * 1000) / 10)];
            }).concat([[{ content: 'Total eskalasi (tidak termasuk B0)', colSpan: 3, styles: { fontStyle: 'bold' } }, { content: numText(escTotal), styles: { fontStyle: 'bold', halign: 'right' } }, { content: escTotal > 0 ? '100,0%' : '-', styles: { fontStyle: 'bold', halign: 'right' } }]]),
            { 0: { ...center, cellWidth: 14 }, 2: { ...center, cellWidth: 26 }, 3: { ...right, cellWidth: 16 }, 4: { ...right, cellWidth: 22 } });

        block('Rekap pengaduan', ['Indikator', 'Jumlah', 'Persentase'],
            x.pengaduan.map(function (row) { return [row[0], numText(row[1]), pctText(row[2])]; }),
            { 1: { ...right, cellWidth: 24 }, 2: { ...right, cellWidth: 28 } });

        block('Rekap antrean tiket petugas', ['Indikator', 'Nilai'], x.antrean, { 1: { ...right, cellWidth: 50 } });

        const yearTotal = x.tren.values.reduce(function (n, v) { return n + v; }, 0);
        block('Tren pertanyaan per bulan (tahun ' + x.tren.year + ')', ['Bulan', 'Jumlah Pertanyaan', '% dari Total Tahun'],
            x.tren.labels.map(function (label, i) {
                return [label, numText(x.tren.values[i]), yearTotal > 0 ? pctText(Math.round(x.tren.values[i] / yearTotal * 1000) / 10) : '-'];
            }).concat([[{ content: 'Total', styles: { fontStyle: 'bold' } }, { content: numText(yearTotal), styles: { fontStyle: 'bold', halign: 'right' } }, { content: yearTotal > 0 ? '100,0%' : '-', styles: { fontStyle: 'bold', halign: 'right' } }]]),
            { 1: { ...right, cellWidth: 40 }, 2: { ...right, cellWidth: 40 } },
            {
                didParseCell: function (hook) {
                    if (hook.section === 'body' && hook.row.index === x.tren.selected) {
                        hook.cell.styles.fillColor = [230, 238, 248];
                        hook.cell.styles.fontStyle = 'bold';
                    }
                },
            });

        const img = chartImage();
        if (img) {
            // Jaga rasio asli grafik: tinggi dibatasi 75 mm, lebar menyesuaikan dan diratakan ke tengah.
            const full = page.w - margin.left - margin.right;
            const height = Math.min(full * img.ratio, 75);
            const width = height / img.ratio;
            if (y + height > page.h - margin.bottom) {
                doc.addPage();
                y = margin.top;
            }
            doc.addImage(img.data, 'PNG', margin.left + (full - width) / 2, y, width, height);
            y += height + 10;
        }

        // Catatan.
        section('Catatan', 30);
        doc.setFont('helvetica', 'italic');
        doc.setFontSize(8);
        doc.setTextColor(100, 116, 139);
        [
            '1. Persentase dibulatkan satu desimal; tanda "-" berarti dasar perhitungan 0.',
            '2. "Terjawab Otomatis" = jawaban bot dari FAQ ditambah seluruh jawaban AI; persentasenya terhadap seluruh jawaban (otomatis + petugas).',
            '3. "Dijawab di Luar Jam Kerja" dihitung menurut waktu jawaban dikirim; pesan gagal kirim tidak dihitung.',
            '4. Jam layanan: ' + x.meta.serviceHours + '. Akhir pekan dan hari libur nasional/cuti bersama dianggap tutup.',
        ].forEach(function (line) {
            const wrapped = doc.splitTextToSize(line, page.w - margin.left - margin.right);
            doc.text(wrapped, margin.left, y);
            y += wrapped.length * 4;
        });

        // Footer semua halaman: waktu cetak + nomor halaman.
        const pages = doc.internal.getNumberOfPages();
        for (let i = 1; i <= pages; i++) {
            doc.setPage(i);
            doc.setDrawColor(213, 221, 232);
            doc.setLineWidth(0.2);
            doc.line(margin.left, page.h - 13, page.w - margin.right, page.h - 13);
            doc.setFont('helvetica', 'normal');
            doc.setFontSize(7.5);
            doc.setTextColor(100, 116, 139);
            doc.text('Dicetak ' + printedAt + ' oleh ' + x.meta.generatedBy, margin.left, page.h - 8);
            doc.text('Halaman ' + i + ' dari ' + pages, page.w - margin.right, page.h - 8, { align: 'right' });
        }

        doc.save(fileBase + '.pdf');
    }

    document.addEventListener('DOMContentLoaded', function () {
        const btnExcel = document.getElementById('btnExportExcel');
        const btnPdf = document.getElementById('btnExportPDF');

        if (btnExcel) {
            btnExcel.addEventListener('click', function () {
                exportExcel().catch(function (e) {
                    console.error(e);
                    alert('Ekspor Excel gagal: ' + e.message);
                });
            });
        }

        if (btnPdf) {
            btnPdf.addEventListener('click', function () {
                try {
                    exportPdf();
                } catch (e) {
                    console.error(e);
                    alert('Ekspor PDF gagal: ' + e.message);
                }
            });
        }
    });
})();
