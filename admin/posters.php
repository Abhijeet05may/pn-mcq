<?php
/**
 * Posters for the students' carousel (lib/Posters.php): add, change,
 * order, switch off and delete. Shown at the top of the dashboard and the
 * Practice and Mock papers pages, to the groups each poster is for.
 *
 * The page shows what students see now (the posters showing, in order,
 * as on a computer or a phone), every poster as a card, and the form.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('posters');

$by = (string)(Auth::user()['name'] ?? 'Admin');
$editId = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            Posters::save($editId, $_POST, $_FILES, $by);
            flash($editId ? 'Poster saved.' : 'Poster added.');
            redirect('admin/posters.php');
        }
        $id = (int)($_POST['poster'] ?? 0);
        if ($action === 'up' || $action === 'down') {
            Posters::move($id, $action === 'up' ? -1 : 1);
            redirect('admin/posters.php');
        }
        if ($action === 'toggle') {
            Db::run('UPDATE posters SET is_active = 1 - is_active WHERE id = ?', [$id]);
            redirect('admin/posters.php');
        }
        if ($action === 'delete') {
            Posters::delete($id);
            flash('Poster deleted.');
            redirect('admin/posters.php');
        }
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$posters = Posters::all();
$edit = $editId > 0 ? Posters::find($editId) : null;
$posted = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save';
// A refused save is drawn again from what was sent, which need not carry
// every field (an unticked box sends nothing).
$f = $posted ? $_POST + ['title' => '', 'link_url' => '', 'audience' => [], 'starts' => '', 'ends' => '', 'is_active' => 0] : ($edit ? [
    'title' => $edit['title'], 'link_url' => $edit['link_url'],
    'audience' => explode(',', (string)$edit['audience']),
    'starts' => $edit['starts_at'] ? substr((string)$edit['starts_at'], 0, 10) : '',
    'ends' => $edit['ends_at'] ? substr((string)$edit['ends_at'], 0, 10) : '',
    'is_active' => $edit['is_active'],
] : ['title' => '', 'link_url' => '', 'audience' => array_keys(Posters::AUDIENCES), 'starts' => '', 'ends' => '', 'is_active' => 1]);

// Counts for the figures, and the carousel as it is now: showing, in order, at most MAX_SHOWN.
$tally = ['showing' => 0, 'later' => 0, 'off' => 0];
$live = [];
foreach ($posters as $p) {
    $st = Posters::status($p)[0];
    if ($st === 'Showing') {
        $tally['showing']++;
        if (count($live) < Posters::MAX_SHOWN) {
            $live[] = $p;
        }
    } elseif (str_starts_with($st, 'Starts')) {
        $tally['later']++;
    } else {
        $tally['off']++;
    }
}
$dates = static function (array $p): string {
    if (!$p['starts_at'] && !$p['ends_at']) {
        return 'Always';
    }
    return ($p['starts_at'] ? date('j M Y', strtotime((string)$p['starts_at'])) : 'Now')
        . ' – ' . ($p['ends_at'] ? date('j M Y', strtotime((string)$p['ends_at'])) : 'no end');
};

$pageTitle = 'Posters';
$area      = AREA_ADMIN;
$navKey    = 'posters';
// The form is a window (1.93.0): open while a poster is being changed, or a save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $edit !== null);
require __DIR__ . '/../includes/header.php';
?>
<style>
    .pst-top { display: flex; align-items: center; justify-content: space-between; gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-4); }
    .pst-top .stat-grid { flex: 1; margin-bottom: 0; }
    .stat-of { font-size: 15px; font-weight: 500; color: var(--text-muted); }

    /* What students see now */
    .pst-view-head { display: flex; align-items: center; justify-content: space-between; gap: var(--space-3); }
    .pst-seg { display: inline-flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
    .pst-seg button { border: 0; background: var(--surface-raised); color: var(--text-secondary); padding: 6px 14px; font: inherit; font-size: 13px; cursor: pointer; }
    .pst-seg button + button { border-left: 1px solid var(--border); }
    .pst-seg button[aria-pressed="true"] { background: var(--accent); color: var(--text-on-accent); }
    .pst-stage { background: var(--surface-sunken); border: 1px solid var(--border); border-radius: var(--radius-lg); padding: var(--space-4); display: grid; place-items: center; }
    .pst-frame { width: 100%; max-width: 860px; }
    .pst-stage.is-phone .pst-frame { max-width: 320px; border: 8px solid var(--text-primary); border-radius: 26px; padding: 10px 0 14px; background: var(--surface-raised); }
    .pst-row { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; gap: 10px; scrollbar-width: none; }
    .pst-row::-webkit-scrollbar { display: none; }
    .pst-slide { flex: 0 0 100%; scroll-snap-align: start; position: relative; }
    .pst-slide img { display: block; width: 100%; aspect-ratio: 4 / 1; object-fit: cover; border-radius: var(--radius); }
    .pst-stage.is-phone .pst-slide { padding: 0 10px; }
    .pst-stage.is-phone .pst-slide img { aspect-ratio: 2 / 1; }
    .pst-stage.is-phone .pst-slide img.is-wide { object-fit: contain; background: var(--surface-sunken); }
    .pst-dots { display: flex; justify-content: center; gap: 6px; margin-top: 10px; }
    .pst-dots i { width: 7px; height: 7px; border-radius: 50%; background: var(--text-faint); }
    .pst-dots i.is-on { background: var(--accent); width: 18px; border-radius: 4px; }
    .pst-caption { margin: var(--space-3) auto 0; text-align: center; max-width: none; }

    /* Every poster */
    .pst-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(420px, 1fr)); gap: var(--space-4); padding: var(--space-4); }
    @media (max-width: 560px) { .pst-grid { grid-template-columns: 1fr; } }
    .pst-card { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); overflow: hidden; display: flex; flex-direction: column; }
    .pst-card.is-editing { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    .pst-card.is-dim .pst-pic img { opacity: .55; filter: grayscale(.4); }
    .pst-pic { position: relative; background: var(--surface-sunken); }
    .pst-pic img.wide { display: block; width: 100%; aspect-ratio: 4 / 1; object-fit: cover; }
    .pst-pic .phone { position: absolute; right: 10px; bottom: -18px; width: 76px; aspect-ratio: 2 / 1; object-fit: cover; border-radius: 6px; border: 2px solid var(--surface-raised); box-shadow: var(--shadow-sm); }
    .pst-order { position: absolute; left: 10px; top: 10px; min-width: 26px; height: 26px; padding: 0 7px; border-radius: 13px; display: inline-grid; place-items: center; font-size: 12px; font-weight: 700; background: var(--surface-raised); color: var(--text-primary); box-shadow: var(--shadow-sm); }
    .pst-pic .pill { position: absolute; right: 10px; top: 10px; background: var(--surface-raised); }
    .pst-body { padding: var(--space-4); padding-top: 22px; display: grid; gap: 6px; flex: 1; }
    .pst-title { font-weight: 600; color: var(--text-primary); line-height: 1.35; padding-right: 80px; }
    .pst-link { font-size: 13px; color: var(--text-muted); overflow-wrap: anywhere; }
    .pst-meta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
    .pst-chip { font-size: 12px; padding: 2px 9px; border-radius: var(--radius-pill); border: 1px solid var(--border); color: var(--text-secondary); background: var(--surface-sunken); }
    .pst-foot { display: flex; align-items: center; gap: var(--space-2); flex-wrap: wrap; padding: var(--space-3) var(--space-4); border-top: 1px solid var(--border); background: var(--surface-sunken); }
    .pst-foot .grow { flex: 1; }
    .pst-move { display: inline-flex; gap: 2px; }

    /* The form */
    .pst-form { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr); gap: var(--space-5); }
    @media (max-width: 1000px) { .pst-form { grid-template-columns: 1fr; } }
    .pst-drop { position: relative; display: block; border: 2px dashed var(--border-strong); border-radius: var(--radius-lg); background: var(--surface-sunken); cursor: pointer; overflow: hidden; }
    .pst-drop:hover, .pst-drop:focus-within, .pst-drop.is-over { border-color: var(--accent); }
    .pst-drop input[type=file] { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
    .pst-drop .ratio { display: grid; place-items: center; text-align: center; color: var(--text-muted); font-size: 13px; padding: var(--space-3); }
    .pst-drop.wide .ratio { aspect-ratio: 4 / 1; }
    .pst-drop.phone { max-width: 280px; }
    .pst-drop.phone .ratio { aspect-ratio: 2 / 1; }
    .pst-drop img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .pst-drop .ratio b { display: block; color: var(--text-primary); font-size: 14px; margin-bottom: 2px; }
    .pst-drop-label { display: flex; justify-content: space-between; align-items: baseline; gap: var(--space-2); }
    .pst-who { display: flex; flex-wrap: wrap; gap: var(--space-2); }
    .pst-who label { margin: 0; cursor: pointer; }
    .pst-who input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .pst-who span { display: inline-block; padding: 6px 14px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-raised); color: var(--text-secondary); font-size: 14px; }
    .pst-who input:checked + span { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
    .pst-who input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
</style>

<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; endif; ?>

<div class="pst-top">
    <div class="stat-grid">
        <div class="stat-card"><div class="stat-val"><?= $tally['showing'] ?> <span class="stat-of">/ <?= Posters::MAX_SHOWN ?> at most</span></div><div class="stat-label">Showing now</div></div>
        <div class="stat-card"><div class="stat-val"><?= $tally['later'] ?></div><div class="stat-label">Start on a later day</div></div>
        <div class="stat-card"><div class="stat-val"><?= $tally['off'] ?></div><div class="stat-label">Switched off or ended</div></div>
    </div>
    <a class="btn btn-primary" href="<?= e(url('admin/posters.php?open=poster')) ?>#pp-poster"<?= $edit ? '' : ' data-pp="pp-poster"' ?>>+ Add a poster</a>
</div>

<div class="panel">
    <div class="panel-head pst-view-head">
        <span>What students see now</span>
        <?php if ($live): ?>
            <span class="pst-seg" role="group" aria-label="Preview on">
                <button type="button" data-view="wide" aria-pressed="true">Computer</button>
                <button type="button" data-view="phone" aria-pressed="false">Phone</button>
            </span>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <?php if (!$live): ?>
            <div class="empty-state"><strong>No poster is showing</strong>Students see no carousel until one is switched on and its first day has come.</div>
        <?php else: ?>
            <div class="pst-stage" id="pst-stage">
                <div class="pst-frame">
                    <div class="pst-row" id="pst-row">
                        <?php foreach ($live as $p): ?>
                            <div class="pst-slide">
                                <img src="<?= e(image_url($p['image'])) ?>" data-wide="<?= e(image_url($p['image'])) ?>" data-phone="<?= e(image_url($p['image_mobile'] ?: $p['image'])) ?>" data-has-phone="<?= $p['image_mobile'] ? '1' : '0' ?>" alt="<?= e($p['title']) ?>">
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="pst-dots" id="pst-dots" aria-hidden="true"><?php foreach ($live as $i => $p): ?><i class="<?= $i === 0 ? 'is-on' : '' ?>"></i><?php endforeach; ?></div>
                </div>
            </div>
            <p class="hint pst-caption">In this order, turning every five seconds. Each student sees only the posters meant for them<?= $tally['showing'] > Posters::MAX_SHOWN ? '; only the first ' . Posters::MAX_SHOWN . ' appear' : '' ?>.</p>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-head">All posters · <?= count($posters) ?></div>
    <?php if (!$posters): ?>
        <div class="panel-body"><div class="empty-state"><strong>No posters yet</strong>Press Add a poster. Until then students see no carousel at all.</div></div>
    <?php else: ?>
        <div class="pst-grid">
            <?php foreach ($posters as $i => $p):
                [$label, $cls] = Posters::status($p);
                $dim = $label === 'Off' || $label === 'Ended'; ?>
                <article class="pst-card<?= $edit && (int)$edit['id'] === (int)$p['id'] ? ' is-editing' : '' ?><?= $dim ? ' is-dim' : '' ?>" aria-label="<?= e($p['title']) ?>">
                    <div class="pst-pic">
                        <img class="wide" src="<?= e(image_url($p['image'])) ?>" alt="">
                        <span class="pst-order" title="Place in the carousel"><?= $i + 1 ?></span>
                        <span class="pill <?= $cls ?>"><?= e($label) ?></span>
                        <?php if ($p['image_mobile']): ?><img class="phone" src="<?= e(image_url($p['image_mobile'])) ?>" alt="" title="Phone picture"><?php endif; ?>
                    </div>
                    <div class="pst-body">
                        <div class="pst-title"><?= e($p['title']) ?></div>
                        <div class="pst-link"><?= $p['link_url'] ? 'Opens ' . e((string)$p['link_url']) : 'No link: a picture only' ?></div>
                        <div class="pst-meta">
                            <span class="pst-chip"><?= e(Posters::audienceLabel((string)$p['audience'])) ?></span>
                            <span class="pst-chip"><?= e($dates($p)) ?></span>
                            <span class="pst-chip"><?= $p['image_mobile'] ? 'Own phone picture' : 'Wide picture on phones' ?></span>
                        </div>
                    </div>
                    <div class="pst-foot">
                        <span class="pst-move">
                            <?php foreach (['up' => ['↑', 'Move earlier', $i === 0], 'down' => ['↓', 'Move later', $i === count($posters) - 1]] as $act => [$sym, $lbl, $off]): ?>
                                <form method="post" action="posters.php" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="<?= $act ?>">
                                    <input type="hidden" name="poster" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="btn btn-sm" aria-label="<?= e($lbl) ?>" title="<?= e($lbl) ?>" <?= $off ? 'disabled' : '' ?>><?= $sym ?></button>
                                </form>
                            <?php endforeach; ?>
                        </span>
                        <span class="grow"></span>
                        <a class="btn btn-sm" href="<?= e(url('admin/posters.php?edit=' . (int)$p['id'])) ?>">Edit</a>
                        <form method="post" action="posters.php" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="poster" value="<?= (int)$p['id'] ?>">
                            <button type="submit" class="btn btn-sm"><?= (int)$p['is_active'] ? 'Switch off' : 'Switch on' ?></button>
                        </form>
                        <form method="post" action="posters.php" class="inline-form" onsubmit="return confirm('Delete this poster and its pictures?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="poster" value="<?= (int)$p['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?= pp_open('poster', $edit ? 'Edit "' . $edit['title'] . '"' : 'Add a poster', 'A picture that turns at the top of the students\' dashboard and test pages.', $formOpen, 'xwide') ?>
        <form method="post" action="posters.php<?= $edit ? '?edit=' . (int)$edit['id'] : '' ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
          <div class="pst-form">

            <div>
                <div class="form-group">
                    <div class="pst-drop-label">
                        <label class="form-label" for="p-wide">Wide picture</label>
                        <span class="hint" style="margin: 0;">1600 × 400 (4 to 1) · JPG, PNG, WEBP · up to 3 MB</span>
                    </div>
                    <label class="pst-drop wide" id="pv-wide">
                        <input type="file" id="p-wide" name="image" accept="image/jpeg,image/png,image/webp" <?= $edit ? '' : 'required' ?> data-preview="pv-wide">
                        <span class="ratio"><span><b><?= $edit ? 'Choose a picture to replace it' : 'Choose or drop the wide picture' ?></b>Shown on computers, cut to this shape</span></span>
                        <?php if ($edit): ?><img src="<?= e(image_url($edit['image'])) ?>" alt=""><?php endif; ?>
                    </label>
                    <p class="hint">Keep words away from the edges: a little may be trimmed to fit.</p>
                </div>
                <div class="form-group">
                    <div class="pst-drop-label">
                        <label class="form-label" for="p-phone">Phone picture <span class="hint">(optional)</span></label>
                        <span class="hint" style="margin: 0;">800 × 400 (2 to 1)</span>
                    </div>
                    <label class="pst-drop phone" id="pv-phone">
                        <input type="file" id="p-phone" name="image_mobile" accept="image/jpeg,image/png,image/webp" data-preview="pv-phone">
                        <span class="ratio"><span><b>Choose or drop</b>Without one, phones show the wide picture whole</span></span>
                        <?php if ($edit && $edit['image_mobile']): ?><img src="<?= e(image_url($edit['image_mobile'])) ?>" alt=""><?php endif; ?>
                    </label>
                    <?php if ($edit && $edit['image_mobile']): ?>
                        <label class="check-inline" style="margin-top: var(--space-2);"><input type="checkbox" name="remove_mobile" value="1"> <span>Remove the phone picture</span></label>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <div class="form-group">
                    <label class="form-label" for="p-title">Title</label>
                    <input type="text" id="p-title" name="title" class="form-control" maxlength="120" required value="<?= e((string)$f['title']) ?>" placeholder="JEE Mains mock series: every Sunday from 1 December">
                    <p class="hint">What the poster says, read out to students who cannot see it.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-link">Opens <span class="hint">(optional)</span></label>
                    <input type="text" id="p-link" name="link_url" class="form-control" maxlength="500" value="<?= e((string)$f['link_url']) ?>" placeholder="student/plans.php or https://…">
                    <p class="hint">A page of this site, or another site, which opens in a new tab. Empty: a picture only.</p>
                </div>
                <div class="form-group">
                    <span class="form-label">Show to</span>
                    <div class="pst-who">
                        <?php foreach (Posters::AUDIENCES as $k => $lbl): ?>
                            <label><input type="checkbox" name="audience[]" value="<?= e($k) ?>" <?= in_array($k, (array)$f['audience'], true) ? 'checked' : '' ?>><span><?= e($lbl) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="field-row">
                    <div class="form-group"><label class="form-label" for="p-s">First day <span class="hint">(optional)</span></label><input type="date" id="p-s" name="starts" class="form-control" value="<?= e((string)$f['starts']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="p-e">Last day <span class="hint">(optional)</span></label><input type="date" id="p-e" name="ends" class="form-control" value="<?= e((string)$f['ends']) ?>"></div>
                </div>
                <div class="form-group">
                    <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= !empty($f['is_active']) ? 'checked' : '' ?>> <span>Show this poster to students</span></label>
                </div>
            </div>
          </div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/posters.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $edit ? 'Save changes' : 'Add poster' ?></button></div>
        </form>
<?= pp_close() ?>

<script>
(function () {
    // A chosen or dropped picture is shown at once, cut to the carousel's
    // shape, so the trimmed edges can be seen before saving. Nothing is
    // sent until Save.
    document.querySelectorAll('input[type=file][data-preview]').forEach(function (inp) {
        var box = document.getElementById(inp.dataset.preview);
        function show() {
            var file = inp.files && inp.files[0];
            if (!box || !file) return;
            var img = box.querySelector('img');
            if (!img) { img = document.createElement('img'); img.alt = ''; box.appendChild(img); }
            img.src = URL.createObjectURL(file);
        }
        inp.addEventListener('change', show);
        ['dragenter', 'dragover'].forEach(function (ev) { box.addEventListener(ev, function () { box.classList.add('is-over'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { box.addEventListener(ev, function () { box.classList.remove('is-over'); }); });
    });

    // The preview: computer or phone, and the dot of the poster in view.
    var stage = document.getElementById('pst-stage');
    if (!stage) return;
    var row = document.getElementById('pst-row');
    var dots = document.querySelectorAll('#pst-dots i');
    document.querySelectorAll('.pst-seg button').forEach(function (b) {
        b.addEventListener('click', function () {
            var phone = b.getAttribute('data-view') === 'phone';
            stage.classList.toggle('is-phone', phone);
            document.querySelectorAll('.pst-seg button').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
            row.querySelectorAll('img').forEach(function (img) {
                img.src = phone ? img.dataset.phone : img.dataset.wide;
                img.classList.toggle('is-wide', phone && img.dataset.hasPhone !== '1');
            });
            row.scrollLeft = 0;
        });
    });
    row.addEventListener('scroll', function () {
        var i = Math.round(row.scrollLeft / Math.max(1, row.clientWidth));
        dots.forEach(function (d, k) { d.classList.toggle('is-on', k === i); });
    }, { passive: true });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
