<?php
use App\Auth;
use App\Helper;
use App\School;
use App\Session;

Auth::requireLogin();
$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;
if (!School::isQuizWiz($schoolId) && !Auth::isSuperAdmin()) {
    Session::flash('error', 'Brain Puzzles are only available inside the QuizWiz portal.');
    Helper::redirect('/dashboard');
}

$puzzles = [
    [
        'tag' => 'Math Logic • Senior Division',
        'title' => 'The Geometric Triplet Matrix',
        'body' => "Examine the mathematical relationship between the numbers in each row. What number replaces the question mark (?)?\n\nRow 1: 3 → 9 → 27\nRow 2: 4 → 16 → 64\nRow 3: 5 → 25 → ?",
        'hint' => 'Each row follows n, n², n³.',
        'solution' => '125 (5³ = 125).'
    ],
    [
        'tag' => 'Lateral Thinking • High School Classic',
        'title' => 'The 45-Minute Burning Ropes',
        'body' => 'You have two ropes. Each rope takes exactly 60 minutes to burn completely from end to end, but they burn unevenly. With only a box of matches, how can you measure exactly 45 minutes?',
        'hint' => 'Lighting both ends of a rope halves its burn time to 30 minutes.',
        'solution' => 'Light Rope 1 at both ends and Rope 2 at one end simultaneously. When Rope 1 finishes (30 mins), light the other end of Rope 2 (15 mins remaining). Total = 45 minutes.'
    ],
    [
        'tag' => 'Code & Cipher • All Classes',
        'title' => 'The Word Value Code',
        'body' => 'In a secret student code, every letter is assigned its alphabetical position (A=1, B=2, ..., Z=26). If CAT = 24 (3+1+20) and DOG = 26 (4+15+7), what is the value of OWL?',
        'hint' => 'O=15, W=23, L=12.',
        'solution' => '50 (15 + 23 + 12 = 50).'
    ]
];

$pageTitle = 'Brain Puzzles — QuizWiz';
require \App\Helper::view('layouts/header.php');
?>
<section style="background:linear-gradient(135deg,#1E1B4B 0%,#312E81 100%); color:#fff; padding:40px 0; text-align:center;">
    <div class="container">
        <span class="badge" style="background:#FF7A18; color:#fff; font-weight:700; margin-bottom:10px;">DAILY BRAIN GYM • LOGIC CHALLENGES</span>
        <h1 style="margin:0; font-size:32px; color:#fff;">Crack the Code. Master the Puzzles.</h1>
        <p style="margin:8px 0 0; color:#C7D2FE;">Stimulate lateral thinking and pattern recognition with curated brain teasers.</p>
    </div>
</section>

<section class="section-sm">
    <div class="container">
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(290px, 1fr)); gap:20px;">
            <?php foreach ($puzzles as $i => $p): ?>
                <div class="card" style="padding:22px; display:flex; flex-direction:column;">
                    <span class="badge badge-primary" style="align-self:flex-start; margin-bottom:10px;"><?= htmlspecialchars($p['tag']) ?></span>
                    <h3 style="margin:0 0 10px;"><?= htmlspecialchars($p['title']) ?></h3>
                    <p style="white-space:pre-line; flex:1; color:var(--il-text);"><?= htmlspecialchars($p['body']) ?></p>
                    <div id="hint_<?= $i ?>" class="alert alert-info" style="display:none; margin-top:10px; font-size:13px;">
                        <strong>Hint:</strong> <?= htmlspecialchars($p['hint']) ?>
                    </div>
                    <div id="sol_<?= $i ?>" class="alert alert-success" style="display:none; margin-top:10px; font-size:13px;">
                        <strong>Solution:</strong> <?= htmlspecialchars($p['solution']) ?>
                    </div>
                    <div style="display:flex; gap:10px; margin-top:14px;">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.getElementById('hint_<?= $i ?>').style.display='block'">Show Hint</button>
                        <button type="button" class="btn btn-sm btn-primary" onclick="document.getElementById('sol_<?= $i ?>').style.display='block'">Full Solution</button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php require \App\Helper::view('layouts/footer.php'); ?>
