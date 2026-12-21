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

if (!function_exists('renderStandaloneReportPrintPage')) {
    /**
     * Render a standalone printable A4 report sheet (no sidebar/topbar chrome).
     */
    function renderStandaloneReportPrintPage(array $cfg): void
    {
        $pageTitle   = $cfg['page_title'] ?? 'Report';
        $reportTitle = $cfg['report_title'] ?? 'REPORT';
        $backLabel   = $cfg['back_label'] ?? 'Back to Report';
        $backUrl     = $cfg['back_url'] ?? 'index.php';
        $startDate   = $cfg['start_date'] ?? '';
        $endDate     = $cfg['end_date'] ?? '';
        $subtitle    = trim((string) ($cfg['subtitle'] ?? ''));
        $emptyText   = trim((string) ($cfg['empty_text'] ?? ''));
        $compact     = !empty($cfg['compact']);
        $headerBg    = (string) ($cfg['header_bg'] ?? '#e5e9f0');
        $headerColor = (string) ($cfg['header_color'] ?? '#111827');
        $borderColor = (string) ($cfg['border_color'] ?? '#111827');
        $columns     = $cfg['columns'] ?? [];
        $rows        = $cfg['rows'] ?? [];
        $footerCells = $cfg['footer_cells'] ?? [];
        $userDisplay = $cfg['user_display'] ?? 'Admin';
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> | AMAANI ELECTRONICS</title>
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            background: #f1f5f9;
            color: #111827;
            margin: 0;
            padding: 20px 14px;
            font-size: 11px;
            line-height: 1.4;
        }
        .no-print-bar {
            max-width: 820px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid #d1d5db;
            background: #ffffff;
            color: #374151;
        }
        .btn:hover { background: #f9fafb; }
        .btn-print { background: #059669; border-color: #059669; color: #ffffff; }
        .btn-print:hover { background: #047857; }
        .sheet {
            max-width: 820px;
            min-height: 1040px;
            margin: 0 auto;
            background: #ffffff;
            padding: 28px 34px 22px;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08);
            display: flex;
            flex-direction: column;
        }
        .header-block {
            text-align: center;
            padding-bottom: 10px;
            border-bottom: 2px solid #dc2626;
        }
        .brand-title {
            margin: 0;
            font-size: 20px;
            font-weight: 900;
            color: #dc2626;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .brand-tagline { margin: 4px 0; font-size: 11px; font-style: italic; color: #374151; }
        .brand-contact { margin: 0; font-size: 10.5px; color: #4b5563; font-weight: 600; }
        .zaad { color: #059669; font-weight: 800; }
        .edahab { color: #d97706; font-weight: 800; }
        .doc-title {
            text-align: center;
            margin: 14px 0 16px;
            font-size: 13.5px;
            font-weight: 900;
            color: #dc2626;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        .filter-meta {
            text-align: center;
            margin: -10px 0 14px;
            font-size: 10px;
            color: #6b7280;
            font-weight: 600;
        }
        table.report-table { width: 100%; border-collapse: collapse; font-size: <?= $compact ? '9.5px' : '11px' ?>; }
        table.report-table thead { display: table-header-group; }
        table.report-table tfoot { display: table-row-group; }
        table.report-table tr { break-inside: avoid; page-break-inside: avoid; }
        table.report-table th,
        table.report-table td { border: 1.5px solid <?= htmlspecialchars($borderColor) ?>; padding: <?= $compact ? '5px 6px' : '7px 10px' ?>; }
        .badge-margin {
            display: inline-block;
            background: #059669;
            color: #ffffff;
            padding: 2px 6px;
            border-radius: 4px;
            font-weight: 800;
            font-size: 9px;
        }
        table.report-table thead th {
            background: <?= htmlspecialchars($headerBg) ?>;
            color: <?= htmlspecialchars($headerColor) ?>;
            font-weight: 800;
            text-align: center;
        }
        table.report-table tfoot td { background: #e5e9f0; font-weight: 800; color: #111827; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-left { text-align: left; }
        .footer-strip {
            margin-top: auto;
            padding-top: 8px;
            border-top: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            font-size: 9px;
            color: #6b7280;
        }
        .footer-brand { color: #dc2626; font-weight: 900; }
        @media print {
            body {
                background: #ffffff;
                padding: 0;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .no-print-bar { display: none !important; }
            .sheet {
                border: none;
                border-radius: 0;
                box-shadow: none;
                padding: 0;
                max-width: 100%;
                width: 100%;
                min-height: 271mm;
            }
        }
    </style>
</head>
<body>
    <div class="no-print-bar">
        <a href="<?= htmlspecialchars($backUrl) ?>" class="btn">&larr; <?= htmlspecialchars($backLabel) ?></a>
        <button type="button" onclick="window.print()" class="btn btn-print">&#128424; Print Report</button>
    </div>

    <div class="sheet">
        <div class="header-block">
            <h1 class="brand-title">AMAANI ELECTRONICS</h1>
            <p class="brand-tagline">Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</p>
            <p class="brand-contact">
                &#128222; Tel: 634547497 / 0634515815 &nbsp;|&nbsp;
                <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp;
                <span class="edahab">eDahab: 721118</span>
            </p>
        </div>

        <h2 class="doc-title"><?= htmlspecialchars($reportTitle) ?></h2>
        <?php if ($subtitle !== ''): ?>
            <div class="filter-meta"><?= htmlspecialchars($subtitle) ?></div>
        <?php elseif ($startDate !== '' || $endDate !== ''): ?>
            <div class="filter-meta">
                Period: <?= $startDate !== '' ? htmlspecialchars(date('d/m/Y', strtotime($startDate))) : 'Start' ?>
                &ndash;
                <?= $endDate !== '' ? htmlspecialchars(date('d/m/Y', strtotime($endDate))) : 'Today' ?>
            </div>
        <?php endif; ?>

        <table class="report-table">
            <thead>
                <tr>
                    <?php foreach ($columns as $col): ?>
                        <th<?= !empty($col['width']) ? ' style="width:' . htmlspecialchars($col['width']) . ';"' : '' ?>><?= htmlspecialchars($col['label']) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows) && $emptyText !== ''): ?>
                    <tr>
                        <td colspan="<?= max(1, count($columns)) ?>" class="text-center" style="color:#6b7280; padding:10px;"><?= htmlspecialchars($emptyText) ?></td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($rows as $rowCells): ?>
                    <tr>
                        <?php foreach ($rowCells as $idx => $cell):
                            $align = $columns[$idx]['align'] ?? 'text-left';
                            $styles = [];
                            if (!empty($columns[$idx]['bold'])) {
                                $styles[] = 'font-weight:700';
                            }
                            if (!empty($columns[$idx]['color'])) {
                                $styles[] = 'color:' . $columns[$idx]['color'];
                            }
                            if (is_array($cell) && !empty($cell['style'])) {
                                $styles[] = $cell['style'];
                            }
                            $styleAttr = !empty($styles) ? ' style="' . htmlspecialchars(implode(';', $styles)) . '"' : '';
                        ?>
                            <td class="<?= htmlspecialchars($align) ?>"<?= $styleAttr ?>>
                                <?php if (is_array($cell) && isset($cell['html'])): ?>
                                    <?= $cell['html'] ?>
                                <?php else: ?>
                                    <?= htmlspecialchars((string) (is_array($cell) ? ($cell['text'] ?? '') : $cell)) ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <?php foreach ($footerCells as $fc):
                        $colspan = !empty($fc['colspan']) ? ' colspan="' . intval($fc['colspan']) . '"' : '';
                        $align   = !empty($fc['align']) ? ' class="' . htmlspecialchars($fc['align']) . '"' : '';
                        $fStyle  = !empty($fc['style']) ? ' style="' . htmlspecialchars($fc['style']) . '"' : '';
                    ?>
                        <td<?= $colspan . $align . $fStyle ?>><?= htmlspecialchars((string) ($fc['text'] ?? '')) ?></td>
                    <?php endforeach; ?>
                </tr>
            </tfoot>
        </table>

        <div class="footer-strip">
            <div>
                <div><span class="footer-brand">AMAANI ELECTRONICS</span> &bull; <em>Hoyga Qalabka Elektaroonigga ah &amp; Qalabka Casriga ah</em></div>
                <div style="margin-top:2px;">Tel: 634547497 / 0634515815 &nbsp;|&nbsp; <span class="zaad">ZAAD: 509900</span> &nbsp;|&nbsp; <span class="edahab">eDahab: 721118</span></div>
            </div>
            <div>
                Generated: <?= date('d/m/Y h:i A') ?> &bull; User: <?= htmlspecialchars($userDisplay) ?>
            </div>
        </div>
    </div>
</body>
</html>
<?php
        exit;
    }
}
