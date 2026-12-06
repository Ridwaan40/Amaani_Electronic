<?php
if (!function_exists('renderReportLetterhead')) {
    function renderReportLetterhead(string $title, string $subtitle = ''): void
    {
        ?>
        <div class="pt-3 text-center space-y-1.5">
            <img src="assets/images/amaani-logo.jpg" alt="Amaani Electronics" class="h-14 mx-auto object-contain">
            <h2 class="text-lg font-black text-[#c00000] tracking-wide uppercase">AMAANI ELECTRONICS</h2>
            <p class="text-[11px] italic text-slate-500">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <p class="text-[10px] font-semibold text-slate-600 flex flex-wrap items-center justify-center gap-3 pt-0.5">
                <span><span class="text-amber-500">&#9742;</span> Tel: 634547497 / 0634515815</span>
                <span class="text-slate-300">|</span>
                <span class="text-emerald-600 font-extrabold">ZAAD: 509900</span>
                <span class="text-slate-300">|</span>
                <span class="text-amber-600 font-extrabold">eDahab: 721118</span>
            </p>
            <div class="border-t-2 border-[#c00000] pt-3 mt-3">
                <h3 class="text-sm font-black text-[#c00000] uppercase tracking-wider"><?= htmlspecialchars($title) ?></h3>
                <?php if ($subtitle !== ''): ?>
                    <p class="text-[10px] text-slate-500 font-medium mt-0.5"><?= htmlspecialchars($subtitle) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}

if (!function_exists('renderReportFooterStrip')) {
    function renderReportFooterStrip(string $userDisplay): void
    {
        ?>
        <div class="pt-4 border-t border-slate-200 flex flex-wrap items-center justify-between gap-2 text-[9px] text-slate-400">
            <div>
                <span class="font-black text-[#c00000]">AMAANI ELECTRONICS</span>
                <span class="mx-1">&bull;</span>
                <span class="italic">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</span>
            </div>
            <div class="font-semibold text-slate-500">
                Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="text-emerald-600 font-bold">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="text-amber-600 font-bold">eDahab: 721118</span>
            </div>
            <div>
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
            </div>
        </div>
        <?php
    }
}
