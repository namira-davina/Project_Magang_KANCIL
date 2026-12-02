document.addEventListener('DOMContentLoaded', function () {
    const barCanvas = document.getElementById('laporanBarChartCanvas');
    const btnExportExcel = document.getElementById('btnExportExcel');
    const btnExportPDF = document.getElementById('btnExportPDF');
    const btnTampilkan = document.getElementById('btnTampilkanLaporan');

    const data = window.KANCIL_LAPORAN || { labels: [], values: [], selectedIndex: -1, periodLabel: '', url: '' };
    const months = data.labels;
    const values = data.values;
    const fileSuffix = (data.periodLabel || '').replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '');
    const reportTitle = data.periodTitle || 'Laporan Bulanan';

    // Bulan terpilih navy gelap, bulan lain biru muda
    const barColors = months.map((_, i) => i === data.selectedIndex ? '#0b1a30' : '#b3cbe8');
    const maxValue = Math.max(5, ...values);

    let laporanChart = null;

    if (barCanvas && typeof Chart !== 'undefined') {
        // Plugin to draw value above each bar
        const topLabelsPlugin = {
            id: 'topLabelsPlugin',
            afterDatasetsDraw(chart) {
                const { ctx } = chart;
                chart.data.datasets.forEach((dataset, i) => {
                    const meta = chart.getDatasetMeta(i);
                    meta.data.forEach((bar, index) => {
                        const val = dataset.data[index];
                        const formattedVal = val.toLocaleString('id-ID');
                        ctx.fillStyle = '#64748b';
                        ctx.font = '500 11px Poppins, sans-serif';
                        ctx.textAlign = 'center';
                        ctx.textBaseline = 'bottom';
                        ctx.fillText(formattedVal, bar.x, bar.y - 6);
                    });
                });
            }
        };

        laporanChart = new Chart(barCanvas, {
            type: 'bar',
            data: {
                labels: months,
                datasets: [{
                    label: 'Jumlah Pertanyaan',
                    data: values,
                    backgroundColor: barColors,
                    borderRadius: 3,
                    barPercentage: 0.6,
                    categoryPercentage: 0.8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0b1a30',
                        titleFont: { family: 'Poppins', size: 12 },
                        bodyFont: { family: 'Poppins', size: 12 },
                        padding: 10,
                        cornerRadius: 6,
                        callbacks: {
                            label: function (context) {
                                return ` ${context.parsed.y.toLocaleString('id-ID')} pertanyaan`;
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        display: false,
                        max: Math.ceil(maxValue * 1.15)
                    },
                    x: {
                        grid: { display: false },
                        ticks: {
                            font: { family: 'Poppins', size: 12, weight: '500' },
                            color: '#475569'
                        }
                    }
                }
            },
            plugins: [topLabelsPlugin]
        });
    }

    // Kolom filter yang tampil mengikuti jenis periode.
    const filterPeriode = document.getElementById('filterPeriode');
    const filterGroups = {
        harian: ['groupTanggal'],
        mingguan: ['groupTanggal'],
        bulanan: ['groupBulan', 'groupTahun'],
        tahunan: ['groupTahun'],
    };

    function syncFilterGroups() {
        if (!filterPeriode) return;
        const visible = filterGroups[filterPeriode.value] || filterGroups.bulanan;
        ['groupTanggal', 'groupBulan', 'groupTahun'].forEach(function (id) {
            const el = document.getElementById(id);
            if (el) el.hidden = !visible.includes(id);
        });
        const labelTanggal = document.getElementById('labelTanggal');
        if (labelTanggal) {
            labelTanggal.textContent = filterPeriode.value === 'mingguan' ? 'MINGGU YANG MEMUAT:' : 'TANGGAL:';
        }
    }

    if (filterPeriode) {
        filterPeriode.addEventListener('change', syncFilterGroups);
        syncFilterGroups();
    }

    if (btnTampilkan) {
        btnTampilkan.addEventListener('click', function () {
            const periode = filterPeriode?.value || 'bulanan';
            const params = new URLSearchParams({ periode: periode });

            if (periode === 'harian' || periode === 'mingguan') {
                const tanggal = document.getElementById('filterTanggal')?.value;
                if (tanggal) params.set('tanggal', tanggal);
            } else {
                if (periode === 'bulanan') params.set('bulan', document.getElementById('filterBulan')?.value);
                params.set('tahun', document.getElementById('filterTahun')?.value);
            }

            window.location.href = `${data.url}?${params.toString()}`;
        });
    }

    // Export Excel using SheetJS
    if (btnExportExcel && typeof XLSX !== 'undefined') {
        btnExportExcel.addEventListener('click', function () {
            const table = document.getElementById('tableFaqLaporan');
            if (!table) return;

            const wb = XLSX.utils.book_new();
            const ws = XLSX.utils.table_to_sheet(table);

            XLSX.utils.book_append_sheet(wb, ws, 'FAQ Populer');

            const tableLuarJam = document.getElementById('tableLuarJamLaporan');
            if (tableLuarJam) {
                XLSX.utils.book_append_sheet(wb, XLSX.utils.table_to_sheet(tableLuarJam), 'Luar Jam Kerja');
            }

            const tableEskalasi = document.getElementById('tableEskalasiLaporan');
            if (tableEskalasi) {
                XLSX.utils.book_append_sheet(wb, XLSX.utils.table_to_sheet(tableEskalasi), 'Eskalasi per Kode');
            }

            const tableAntrean = document.getElementById('tableAntreanLaporan');
            if (tableAntrean) {
                XLSX.utils.book_append_sheet(wb, XLSX.utils.table_to_sheet(tableAntrean), 'Antrean Petugas');
            }

            XLSX.writeFile(wb, `Laporan-KANCIL-SAPA-${fileSuffix}.xlsx`);
        });
    }

    // Export PDF using jsPDF
    if (btnExportPDF && typeof window.jspdf !== 'undefined') {
        btnExportPDF.addEventListener('click', function () {
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF('p', 'mm', 'a4');

            doc.setFontSize(16);
            doc.text(`${reportTitle} KANCIL SAPA`, 14, 18);
            doc.setFontSize(10);
            doc.text(`Kantor Imigrasi Kelas I TPI Cilacap - Rekap Layanan Informasi (${data.periodLabel})`, 14, 25);

            if (typeof doc.autoTable === 'function') {
                let nextY = 32;

                if (document.getElementById('tableLuarJamLaporan')) {
                    doc.autoTable({
                        html: '#tableLuarJamLaporan',
                        startY: nextY,
                        styles: { font: 'helvetica', fontSize: 9 },
                        headStyles: { fillColor: [11, 26, 48], textColor: 255 }
                    });
                    nextY = doc.lastAutoTable.finalY + 10;
                }

                doc.autoTable({
                    html: '#tableFaqLaporan',
                    startY: nextY,
                    styles: { font: 'helvetica', fontSize: 9 },
                    headStyles: { fillColor: [11, 26, 48], textColor: 255 }
                });

                if (document.getElementById('tableEskalasiLaporan')) {
                    doc.autoTable({
                        html: '#tableEskalasiLaporan',
                        startY: doc.lastAutoTable.finalY + 10,
                        styles: { font: 'helvetica', fontSize: 9 },
                        headStyles: { fillColor: [11, 26, 48], textColor: 255 }
                    });
                }

                if (document.getElementById('tableAntreanLaporan')) {
                    doc.autoTable({
                        html: '#tableAntreanLaporan',
                        startY: doc.lastAutoTable.finalY + 10,
                        styles: { font: 'helvetica', fontSize: 9 },
                        headStyles: { fillColor: [11, 26, 48], textColor: 255 }
                    });
                }
            }

            doc.save(`Laporan-KANCIL-SAPA-${fileSuffix}.pdf`);
        });
    }
});
