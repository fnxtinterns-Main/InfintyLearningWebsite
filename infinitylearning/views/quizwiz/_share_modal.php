<div id="qwShareModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div style="background:#fff; border-radius:14px; max-width:460px; width:100%; padding:22px; box-shadow:0 20px 50px rgba(0,0,0,0.25);">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 style="margin:0; font-size:17px;">🏆 Share QuizWiz Competition</h3>
            <button type="button" class="btn btn-xs btn-outline-secondary" onclick="document.getElementById('qwShareModal').style.display='none'">✕</button>
        </div>
        <textarea id="qwShareMsg" rows="4" readonly style="width:100%; padding:10px; border:1px solid var(--il-border); border-radius:8px; font-size:13px; margin-bottom:12px; background:#F8FAFC;"></textarea>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
            <a id="qwShareWa" target="_blank" rel="noopener" class="btn btn-sm" style="background:#25D366; color:#fff; text-align:center; font-weight:700;">💬 WhatsApp</a>
            <a id="qwShareFb" target="_blank" rel="noopener" class="btn btn-sm" style="background:#1877F2; color:#fff; text-align:center; font-weight:700;">📘 Facebook</a>
            <button type="button" onclick="copyQwShare(this)" class="btn btn-sm" style="background:linear-gradient(135deg,#E1306C,#F77737); color:#fff; font-weight:700;">📸 Copy for Instagram</button>
            <a id="qwShareMail" class="btn btn-sm btn-outline-primary" style="text-align:center; font-weight:700;">✉️ Email</a>
        </div>
    </div>
</div>
<script>
function openShareModal(courseId, title, prize) {
    const isProd = /(^|\.)infintylearning\.net$/i.test(window.location.hostname);
    const url = isProd
        ? 'https://quizwiz.infintylearning.net/?course=' + courseId
        : window.location.origin + '/quizwiz/courses?course=' + courseId;
    const prizeText = prize ? ` Prizes: ${prize}!` : '';
    const msg = `🏆 To play & compete in the QUIZWIZ competition ("${title}"), register and enroll now! Beat the timer, climb the leaderboard, and win exciting prizes!${prizeText}\n👉 ${url}`;
    document.getElementById('qwShareMsg').value = msg;
    document.getElementById('qwShareWa').href = 'https://wa.me/?text=' + encodeURIComponent(msg);
    document.getElementById('qwShareFb').href = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url) + '&quote=' + encodeURIComponent(msg);
    document.getElementById('qwShareMail').href = 'mailto:?subject=' + encodeURIComponent('Join QUIZWIZ Competition: ' + title + ' & Win Prizes!') + '&body=' + encodeURIComponent(msg);
    document.getElementById('qwShareModal').style.display = 'flex';
}
function copyQwShare(btn) {
    navigator.clipboard.writeText(document.getElementById('qwShareMsg').value).then(() => {
        const old = btn.innerText;
        btn.innerText = '✅ Copied! Paste anywhere';
        setTimeout(() => btn.innerText = old, 2200);
    });
}
</script>
