<?php
use App\Auth;
use App\Helper;
use App\QuestionBank;

$wbQuestions = [];
$wbUser = Auth::check() ? Auth::user() : null;
$wbIsStaff = $wbUser && in_array($wbUser['role'] ?? '', ['teacher', 'admin'], true);
if ($wbIsStaff) {
    try {
        $wbQuestions = QuestionBank::list([
            'school_id' => !empty($wbUser['school_id']) ? (int)$wbUser['school_id'] : null,
            'limit'     => 60,
        ]);
    } catch (\Throwable $e) {}
}

$pageTitle = 'Interactive Whiteboard — Infinity Learning';
require \App\Helper::view('layouts/header.php');
?>
<section class="section-sm" style="padding:1rem 0 2rem">
    <div class="container" style="max-width:1400px">
        <div class="flex items-center justify-between" style="flex-wrap:wrap;gap:1rem;margin-bottom:1rem">
            <div>
                <a href="javascript:history.back()" class="back-link">← Back</a>
                <h1 style="font-size:1.6rem;margin:.2rem 0">🎨 Interactive Digital Whiteboard</h1>
                <p class="muted" style="font-size:.85rem;margin:0">Live teaching canvas for problem-solving, diagramming, annotations, and coaching.</p>
            </div>
            <div class="flex items-center" style="gap:.5rem;flex-wrap:wrap">
                <?php if ($wbIsStaff): ?>
                    <button type="button" id="btn-toggle-qb" class="btn btn-outline-primary btn-sm" onclick="const d=document.getElementById('wb-qb-drawer'); d.style.display = d.style.display==='none' ? 'block' : 'none';">📚 Drop Question from Bank (<?= count($wbQuestions) ?>)</button>
                <?php endif; ?>
                <?php if (str_contains($_SERVER['HTTP_REFERER'] ?? '', '/chess')): ?>
                    <a href="/chess/live" class="btn btn-secondary btn-sm">♟️ Return to Live Chess</a>
                <?php endif; ?>
                <button type="button" id="btn-save-wb" class="btn btn-primary btn-sm">💾 Download Snapshot (PNG)</button>
            </div>
        </div>

        <?php if ($wbIsStaff): ?>
        <div id="wb-qb-drawer" class="card" style="display:none; padding:14px; margin-bottom:14px; max-height:280px; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:10px; flex-wrap:wrap;">
                <strong>📚 Select a Question to Drop onto Whiteboard</strong>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <input type="text" id="wbQbSearch" class="form-control" placeholder="Search questions..." style="width:210px; padding:6px 10px; font-size:12.5px;" oninput="filterWbQuestions()">
                    <a href="<?= ($wbUser['role'] ?? '') === 'admin' ? '/school/questions' : '/teacher/questions' ?>" class="btn btn-sm btn-primary" style="white-space:nowrap; flex-shrink:0;">+ Upload Questions</a>
                </div>
            </div>
            <?php if (empty($wbQuestions)): ?>
                <div style="padding:16px; text-align:center;" class="muted">
                    No questions in your Question Bank yet. Click <strong>+ Upload Questions</strong> to add or import questions first.
                </div>
            <?php else: ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:8px;">
                <?php foreach ($wbQuestions as $wq): ?>
                    <?php
                        $wqPayload = [
                            'text' => $wq['question_text'] ?? '',
                            'options' => json_decode((string)($wq['options_json'] ?? '[]'), true) ?: [],
                            'image_url' => $wq['image_url'] ?? '',
                        ];
                    ?>
                    <div class="wb-q-item" data-q="<?= Helper::e(strtolower($wq['question_text'] ?? '')) ?>" style="border:1px solid var(--il-border); border-radius:8px; padding:8px 10px; background:#fff; display:flex; flex-direction:column; justify-content:space-between; gap:6px;">
                        <div style="font-size:12px; font-weight:600;"><?= Helper::e(mb_strimwidth((string)($wq['question_text'] ?? ''), 0, 90, '...')) ?></div>
                        <button type="button" class="btn btn-xs btn-primary" onclick='dropQuestionOnBoard(<?= json_encode($wqPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>📌 Drop onto Board</button>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Whiteboard Shell -->
        <div class="card" style="padding:0;overflow:hidden;border-radius:14px;box-shadow:0 12px 30px rgba(0,0,0,0.12)">
            <!-- Top Toolbar -->
            <div class="wb-toolbar" style="display:flex;align-items:center;justify-content:between;gap:.5rem;padding:.75rem 1rem;background:var(--surface-2);border-bottom:1px solid var(--border);flex-wrap:wrap">
                <!-- Drawing Tools -->
                <div class="flex items-center" style="gap:.35rem">
                    <button type="button" class="btn btn-ghost btn-sm tool-btn active" data-tool="pen" title="Pencil / Freehand">✏️ Pen</button>
                    <button type="button" class="btn btn-ghost btn-sm tool-btn" data-tool="highlighter" title="Highlighter">🖍️ Highlight</button>
                    <button type="button" class="btn btn-ghost btn-sm tool-btn" data-tool="line" title="Straight Line">📏 Line</button>
                    <button type="button" class="btn btn-ghost btn-sm tool-btn" data-tool="arrow" title="Pointer Arrow">➡️ Arrow</button>
                    <button type="button" class="btn btn-ghost btn-sm tool-btn" data-tool="rect" title="Rectangle">⬜ Box</button>
                    <button type="button" class="btn btn-ghost btn-sm tool-btn" data-tool="circle" title="Circle">⭕ Circle</button>
                    <button type="button" class="btn btn-ghost btn-sm tool-btn" data-tool="eraser" title="Eraser">🧹 Eraser</button>
                </div>

                <div style="height:24px;width:1px;background:var(--border);margin:0 .3rem"></div>

                <!-- Colors -->
                <div class="flex items-center" style="gap:.35rem">
                    <span class="muted" style="font-size:.78rem">Color:</span>
                    <?php 
                    $colors = ['#1e293b', '#ef4444', '#10b981', '#3b82f6', '#f59e0b', '#8b5cf6', '#ec4899', '#ffffff'];
                    foreach ($colors as $c): ?>
                        <button type="button" class="color-swatch <?= $c === '#1e293b' ? 'active' : '' ?>" data-color="<?= $c ?>" 
                                style="width:22px;height:22px;border-radius:50%;background:<?= $c ?>;border:2px solid <?= $c === '#ffffff' ? '#cbd5e1' : '#fff' ?>;box-shadow:0 1px 3px rgba(0,0,0,0.2);cursor:pointer;outline:none"></button>
                    <?php endforeach; ?>
                </div>

                <div style="height:24px;width:1px;background:var(--border);margin:0 .3rem"></div>

                <!-- Stroke Size -->
                <div class="flex items-center" style="gap:.4rem">
                    <span class="muted" style="font-size:.78rem">Size:</span>
                    <input type="range" id="wb-size" min="2" max="28" value="4" style="width:70px;cursor:pointer">
                    <span id="wb-size-val" style="font-size:.78rem;font-weight:600;min-width:20px">4px</span>
                </div>

                <div style="height:24px;width:1px;background:var(--border);margin:0 .3rem"></div>

                <!-- Background Grid Selector -->
                <div class="flex items-center" style="gap:.4rem">
                    <span class="muted" style="font-size:.78rem">Grid:</span>
                    <select id="wb-grid-select" class="input" style="padding:.2rem .4rem;font-size:.8rem;height:auto">
                        <option value="plain">Plain White</option>
                        <option value="math">Graph Grid</option>
                        <option value="ruled">Ruled Lines</option>
                        <option value="dark">Chalkboard Dark</option>
                    </select>
                </div>

                <div style="margin-left:auto;display:flex;align-items:center;gap:.4rem">
                    <button type="button" id="btn-undo" class="btn btn-ghost btn-sm" title="Undo">↩ Undo</button>
                    <button type="button" id="btn-clear" class="btn btn-ghost btn-sm" style="color:var(--danger)" title="Clear Entire Canvas">🗑️ Clear</button>
                </div>
            </div>

            <!-- Canvas Container -->
            <div id="wb-canvas-wrap" style="position:relative;width:100%;height:750px;background:#ffffff;overflow:hidden;cursor:crosshair">
                <canvas id="wb-canvas" style="position:absolute;top:0;left:0;width:100%;height:100%"></canvas>
            </div>
        </div>
    </div>
</section>

<style>
.tool-btn.active {
    background: var(--primary) !important;
    color: #fff !important;
}
.color-swatch.active {
    outline: 2px solid var(--primary) !important;
    transform: scale(1.15);
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const wrap = document.getElementById('wb-canvas-wrap');
    const canvas = document.getElementById('wb-canvas');
    const ctx = canvas.getContext('2d');

    let currentTool = 'pen';
    let currentColor = '#1e293b';
    let currentSize = 4;
    let isDrawing = false;
    let startX = 0;
    let startY = 0;
    let snapshot = null;
    let history = [];
    const MAX_HISTORY = 20;

    // Canvas resize & resolution
    function resizeCanvas() {
        const rect = wrap.getBoundingClientRect();
        // Save current contents
        const tempCanvas = document.createElement('canvas');
        tempCanvas.width = canvas.width;
        tempCanvas.height = canvas.height;
        const tempCtx = tempCanvas.getContext('2d');
        tempCtx.drawImage(canvas, 0, 0);

        canvas.width = rect.width;
        canvas.height = rect.height;

        redrawBackground();
        ctx.drawImage(tempCanvas, 0, 0);
    }

    function redrawBackground() {
        const gridType = document.getElementById('wb-grid-select').value;
        const w = canvas.width;
        const h = canvas.height;

        if (gridType === 'dark') {
            wrap.style.background = '#0f172a';
        } else {
            wrap.style.background = '#ffffff';
        }

        // Draw background onto canvas underlying style
        if (gridType === 'math') {
            wrap.style.backgroundImage = 'radial-gradient(circle, #cbd5e1 1px, transparent 1px)';
            wrap.style.backgroundSize = '24px 24px';
        } else if (gridType === 'ruled') {
            wrap.style.backgroundImage = 'linear-gradient(#e2e8f0 1px, transparent 1px)';
            wrap.style.backgroundSize = '100% 32px';
        } else {
            wrap.style.backgroundImage = 'none';
        }
    }

    window.addEventListener('resize', resizeCanvas);
    resizeCanvas();
    saveState();

    // Tool Buttons
    document.querySelectorAll('.tool-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.tool-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            currentTool = btn.dataset.tool;
        });
    });

    // Swatches
    document.querySelectorAll('.color-swatch').forEach(sw => {
        sw.addEventListener('click', () => {
            document.querySelectorAll('.color-swatch').forEach(s => s.classList.remove('active'));
            sw.classList.add('active');
            currentColor = sw.dataset.color;
        });
    });

    // Stroke size
    const sizeSlider = document.getElementById('wb-size');
    const sizeVal = document.getElementById('wb-size-val');
    sizeSlider.addEventListener('input', (e) => {
        currentSize = parseInt(e.target.value);
        sizeVal.textContent = currentSize + 'px';
    });

    // Grid select
    document.getElementById('wb-grid-select').addEventListener('change', () => {
        redrawBackground();
    });

    function saveState() {
        if (history.length >= MAX_HISTORY) {
            history.shift();
        }
        history.push(ctx.getImageData(0, 0, canvas.width, canvas.height));
    }

    // Undo
    document.getElementById('btn-undo').addEventListener('click', () => {
        if (history.length > 1) {
            history.pop();
            const prevState = history[history.length - 1];
            ctx.putImageData(prevState, 0, 0);
        }
    });

    // Clear
    document.getElementById('btn-clear').addEventListener('click', () => {
        if (confirm('Clear the entire whiteboard?')) {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            saveState();
        }
    });

    // Download PNG
    document.getElementById('btn-save-wb').addEventListener('click', () => {
        // Create export canvas with baked background
        const expCanvas = document.createElement('canvas');
        expCanvas.width = canvas.width;
        expCanvas.height = canvas.height;
        const expCtx = expCanvas.getContext('2d');

        const gridType = document.getElementById('wb-grid-select').value;
        expCtx.fillStyle = gridType === 'dark' ? '#0f172a' : '#ffffff';
        expCtx.fillRect(0, 0, expCanvas.width, expCanvas.height);
        expCtx.drawImage(canvas, 0, 0);

        const a = document.createElement('a');
        a.download = 'whiteboard-' + new Date().toISOString().slice(0,10) + '.png';
        a.href = expCanvas.toDataURL('image/png');
        a.click();
    });

    // Drawing handlers
    function getCoords(e) {
        const rect = canvas.getBoundingClientRect();
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        return {
            x: clientX - rect.left,
            y: clientY - rect.top
        };
    }

    let lastX = 0, lastY = 0;

    function startDraw(e) {
        isDrawing = true;
        const coords = getCoords(e);
        startX = coords.x;
        startY = coords.y;
        lastX = coords.x;
        lastY = coords.y;
        snapshot = ctx.getImageData(0, 0, canvas.width, canvas.height);

        ctx.beginPath();
        ctx.moveTo(startX, startY);

        if (currentTool === 'eraser') {
            ctx.strokeStyle = '#ffffff';
            ctx.lineWidth = currentSize * 3;
            ctx.globalAlpha = 1.0;
            ctx.globalCompositeOperation = 'source-over';
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
        } else if (currentTool === 'highlighter') {
            ctx.strokeStyle = currentColor;
            ctx.lineWidth = Math.max(16, currentSize * 4);
            ctx.globalAlpha = 0.4;
            ctx.globalCompositeOperation = 'multiply';
            ctx.lineCap = 'square';
            ctx.lineJoin = 'bevel';
        } else {
            ctx.strokeStyle = currentColor;
            ctx.lineWidth = currentSize;
            ctx.globalAlpha = 1.0;
            ctx.globalCompositeOperation = 'source-over';
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
        }
    }

    function draw(e) {
        if (!isDrawing) return;
        const coords = getCoords(e);

        if (currentTool === 'pen' || currentTool === 'eraser') {
            ctx.lineTo(coords.x, coords.y);
            ctx.stroke();
        } else if (currentTool === 'highlighter') {
            ctx.beginPath();
            ctx.moveTo(lastX, lastY);
            ctx.lineTo(coords.x, coords.y);
            ctx.stroke();
            lastX = coords.x;
            lastY = coords.y;
        } else {
            // Restore snapshot for shape preview
            ctx.putImageData(snapshot, 0, 0);
            ctx.beginPath();

            if (currentTool === 'line') {
                ctx.moveTo(startX, startY);
                ctx.lineTo(coords.x, coords.y);
                ctx.stroke();
            } else if (currentTool === 'rect') {
                ctx.strokeRect(startX, startY, coords.x - startX, coords.y - startY);
            } else if (currentTool === 'circle') {
                const radius = Math.sqrt(Math.pow(coords.x - startX, 2) + Math.pow(coords.y - startY, 2));
                ctx.arc(startX, startY, radius, 0, 2 * Math.PI);
                ctx.stroke();
            } else if (currentTool === 'arrow') {
                drawArrow(startX, startY, coords.x, coords.y);
            }
        }
    }

    function drawArrow(fromx, fromy, tox, toy) {
        const headlen = 12 + currentSize;
        const angle = Math.atan2(toy - fromy, tox - fromx);
        ctx.moveTo(fromx, fromy);
        ctx.lineTo(tox, toy);
        ctx.stroke();

        ctx.beginPath();
        ctx.moveTo(tox, toy);
        ctx.lineTo(tox - headlen * Math.cos(angle - Math.PI / 6), toy - headlen * Math.sin(angle - Math.PI / 6));
        ctx.moveTo(tox, toy);
        ctx.lineTo(tox - headlen * Math.cos(angle + Math.PI / 6), toy - headlen * Math.sin(angle + Math.PI / 6));
        ctx.stroke();
    }

    function stopDraw() {
        if (isDrawing) {
            isDrawing = false;
            ctx.globalAlpha = 1.0;
            ctx.globalCompositeOperation = 'source-over';
            ctx.lineCap = 'round';
            saveState();
        }
    }

    canvas.addEventListener('mousedown', startDraw);
    canvas.addEventListener('mousemove', draw);
    window.addEventListener('mouseup', stopDraw);

    // Touch support
    canvas.addEventListener('touchstart', (e) => { e.preventDefault(); startDraw(e); }, { passive: false });
    canvas.addEventListener('touchmove', (e) => { e.preventDefault(); draw(e); }, { passive: false });
    window.addEventListener('touchend', stopDraw);

    // Expose dropQuestionOnBoard for Question Bank integration
    window.dropQuestionOnBoard = function(q) {
        const gridEl = document.getElementById('wb-grid-select');
        const isDark = gridEl && gridEl.value === 'dark';
        ctx.save();
        ctx.globalCompositeOperation = 'source-over';
        ctx.globalAlpha = 1.0;
        ctx.clearRect(0, 0, canvas.width, canvas.height);

        const boxW = Math.min(720, canvas.width - 40);
        ctx.fillStyle = isDark ? '#1E293B' : '#FFFBEB';
        ctx.strokeStyle = '#F59E0B';
        ctx.lineWidth = 2;

        // Word-wrap question + options
        ctx.font = 'bold 18px "Plus Jakarta Sans", sans-serif';
        const lines = [];
        const maxW = q.image_url ? (boxW - 190) : (boxW - 36);
        const words = String(q.text || '').split(/\s+/);
        let cur = '';
        for (const w of words) {
            const test = cur ? cur + ' ' + w : w;
            if (ctx.measureText(test).width > maxW) { lines.push(cur); cur = w; }
            else { cur = test; }
        }
        if (cur) lines.push(cur);

        ctx.font = '15px "Plus Jakarta Sans", sans-serif';
        const optLines = (q.options || []).map((o, idx) => String.fromCharCode(65 + idx) + '. ' + o);

        const boxH = Math.max(130, 34 + lines.length * 24 + optLines.length * 22 + 16);
        ctx.fillRect(20, 20, boxW, boxH);
        ctx.strokeRect(20, 20, boxW, boxH);

        ctx.fillStyle = isDark ? '#F8FAFC' : '#0F172A';
        ctx.font = 'bold 18px "Plus Jakarta Sans", sans-serif';
        let y = 48;
        for (const l of lines) { ctx.fillText(l, 36, y); y += 24; }
        ctx.font = '15px "Plus Jakarta Sans", sans-serif';
        y += 6;
        for (const ol of optLines) { ctx.fillText(ol, 40, y); y += 22; }
        ctx.restore();

        if (q.image_url) {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => {
                ctx.drawImage(img, 20 + boxW - 165, 32, 145, 110);
                saveState();
            };
            img.src = q.image_url;
        } else {
            saveState();
        }
        const drawer = document.getElementById('wb-qb-drawer');
        if (drawer) drawer.style.display = 'none';
    };
});

function filterWbQuestions() {
    const q = (document.getElementById('wbQbSearch').value || '').toLowerCase().trim();
    document.querySelectorAll('.wb-q-item').forEach(el => {
        el.style.display = el.dataset.q.includes(q) ? 'flex' : 'none';
    });
}
</script>

<?php require \App\Helper::view('layouts/footer.php'); ?>
