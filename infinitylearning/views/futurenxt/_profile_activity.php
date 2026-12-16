<?php
use App\FutureNxt\Task;
use App\FutureNxt\DailyUpdate;

$targetEmp = $targetEmployee ?? null;
$targetRole = strtolower((string)($targetEmp['role'] ?? ''));
if (!$targetEmp || in_array($targetRole, ['ceo', 'admin'], true)) {
    return;
}

$targetEmpId = (int)$targetEmp['id'];
$allEmpTasks = $profileEmpTasks ?? Task::listForEmployee($targetEmpId, ['limit' => 50]);
$completedTasks = array_values(array_filter($allEmpTasks, static fn($t) => ($t['status'] ?? '') === 'approved'));
$dailyUpdates = DailyUpdate::list(['employee_id' => $targetEmpId, 'limit' => 50]);
?>
<div class="fnx-grid-2" style="margin-top:24px; gap:20px; align-items:start;">
    <div class="fnx-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; gap:8px;">
            <h3 style="margin:0; font-size:16px; font-weight:800; color:#111827 !important;">✅ Completed Tasks</h3>
            <span class="fnx-badge fnx-badge-success"><?= count($completedTasks) ?> Approved</span>
        </div>
        <?php if (empty($completedTasks)): ?>
            <p style="font-size:13px; color:var(--fnx-muted); margin:0;">No completed/approved tasks yet.</p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:10px; max-height:420px; overflow-y:auto;">
                <?php foreach ($completedTasks as $ct): ?>
                    <div style="padding:11px 13px; background:var(--fnx-bg); border:1px solid var(--fnx-border); border-radius:10px; font-size:13px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
                            <div>
                                <strong style="color:var(--fnx-navy);"><?= htmlspecialchars($ct['title'] ?? '') ?></strong>
                                <div style="font-size:11.5px; color:var(--fnx-muted); font-family:monospace;">
                                    <?= htmlspecialchars($ct['task_code'] ?? '') ?>
                                    <?php if (!empty($ct['approved_at'])): ?>
                                        · Approved <?= date('d M Y', strtotime((string)$ct['approved_at'])) ?>
                                    <?php elseif (!empty($ct['due_date'])): ?>
                                        · Due <?= date('d M Y', strtotime((string)$ct['due_date'])) ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <span class="fnx-badge fnx-badge-success">Approved ✓</span>
                        </div>
                        <?php if (!empty($ct['documentation_pdf'])): ?>
                            <div style="margin-top:6px;">
                                <a href="<?= htmlspecialchars($ct['documentation_pdf']) ?>" target="_blank" style="font-size:12px; color:var(--fnx-orange); text-decoration:none;">📄 View Documentation PDF ↗</a>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="fnx-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; gap:8px;">
            <h3 style="margin:0; font-size:16px; font-weight:800; color:#111827 !important;">📝 Daily Updates History</h3>
            <span class="fnx-badge fnx-badge-info"><?= count($dailyUpdates) ?> Update(s)</span>
        </div>
        <?php if (empty($dailyUpdates)): ?>
            <p style="font-size:13px; color:var(--fnx-muted); margin:0;">No daily updates submitted yet.</p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:10px; max-height:420px; overflow-y:auto;">
                <?php foreach ($dailyUpdates as $du): ?>
                    <div style="padding:11px 13px; background:var(--fnx-bg); border:1px solid var(--fnx-border); border-radius:10px; font-size:13px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; gap:8px;">
                            <strong style="color:var(--fnx-navy);"><?= date('d M Y', strtotime((string)$du['update_date'])) ?></strong>
                            <span class="fnx-badge fnx-badge-orange"><?= htmlspecialchars(ucfirst((string)($du['work_mode'] ?? 'Office'))) ?></span>
                        </div>
                        <div style="color:#1F2937; white-space:pre-line; line-height:1.45;"><?= htmlspecialchars((string)($du['work_done'] ?? '')) ?></div>
                        <?php if (!empty($du['tasks_summary'])): ?>
                            <div style="margin-top:6px; font-size:12px; color:var(--fnx-muted);"><strong>Tasks:</strong> <?= htmlspecialchars((string)$du['tasks_summary']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($du['blockers'])): ?>
                            <div style="margin-top:4px; font-size:12px; color:#B91C1C;"><strong>Blockers:</strong> <?= htmlspecialchars((string)$du['blockers']) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
