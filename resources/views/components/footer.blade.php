
<footer class="main-footer">

    <div class="footer-status-pill">
        <span class="status-dot-amber">●</span>
        <span>Status Operasional | {{ app(\App\Services\Bot\BusinessHours::class)->scheduleText() }}</span>
    </div>

    <div class="footer-copyright">
        © Kantor Imigrasi Kelas I TPI Cilacap • Hak Cipta Dilindungi
    </div>

</footer>
