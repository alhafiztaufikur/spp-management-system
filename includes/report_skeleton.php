<?php
function report_skeleton_rows(): void
{
    ?>
    <div class="report-skeleton" aria-hidden="true">
        <?php for ($row = 0; $row < 4; $row++): ?>
            <div class="report-skeleton-row"><span></span><span></span><span></span><span></span></div>
        <?php endfor; ?>
    </div>
    <?php
}
