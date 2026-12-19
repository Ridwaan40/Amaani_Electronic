<?php
if (!function_exists('renderSalesPagination')) {
    function renderSalesPagination(int $pageNum, int $totalPages, callable $buildUrl): void
    {
        ?>
        <div class="flex items-center gap-1.5 flex-wrap">
            <?php if ($pageNum > 1): ?>
                <a href="<?= htmlspecialchars($buildUrl(['page' => $pageNum - 1])) ?>" class="px-3 py-1 rounded-lg border border-slate-200 text-slate-600 text-xs font-semibold hover:bg-slate-50 transition-colors">
                    Previous
                </a>
            <?php else: ?>
                <span class="px-3 py-1 rounded-lg border border-slate-200 text-slate-300 text-xs font-semibold cursor-not-allowed">
                    Previous
                </span>
            <?php endif; ?>

            <?php
            $winStart = max(1, $pageNum - 2);
            $winEnd   = min($totalPages, $pageNum + 2);
            if ($winStart > 1): ?>
                <a href="<?= htmlspecialchars($buildUrl(['page' => 1])) ?>" class="px-3 py-1 rounded-lg border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 transition-colors">1</a>
                <?php if ($winStart > 2): ?>
                    <span class="px-1 text-slate-400 text-xs">...</span>
                <?php endif; ?>
            <?php endif; ?>

            <?php for ($p = $winStart; $p <= $winEnd; $p++): ?>
                <a href="<?= htmlspecialchars($buildUrl(['page' => $p])) ?>"
                   class="px-3 py-1 rounded-lg text-xs font-bold transition-colors <?= $p === $pageNum ? 'bg-green-600 text-white shadow-xs' : 'border border-slate-200 text-slate-600 hover:bg-slate-50' ?>">
                    <?= $p ?>
                </a>
            <?php endfor; ?>

            <?php if ($winEnd < $totalPages): ?>
                <?php if ($winEnd < $totalPages - 1): ?>
                    <span class="px-1 text-slate-400 text-xs">...</span>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($buildUrl(['page' => $totalPages])) ?>" class="px-3 py-1 rounded-lg border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 transition-colors"><?= $totalPages ?></a>
            <?php endif; ?>

            <?php if ($pageNum < $totalPages): ?>
                <a href="<?= htmlspecialchars($buildUrl(['page' => $pageNum + 1])) ?>" class="px-3 py-1 rounded-lg border border-slate-200 text-slate-600 text-xs font-semibold hover:bg-slate-50 transition-colors">
                    Next
                </a>
            <?php else: ?>
                <span class="px-3 py-1 rounded-lg border border-slate-200 text-slate-300 text-xs font-semibold cursor-not-allowed">
                    Next
                </span>
            <?php endif; ?>
        </div>
        <?php
    }
}
