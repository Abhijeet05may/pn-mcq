<?php
/**
 * The window of what is new since a person last looked (lib/SignInNews.php),
 * drawn by the student's dashboard, the parent's dashboard and every staff
 * page (includes/header.php). Printed open, so it shows without script; the
 * script makes it a modal window and sends "Got it" without leaving the page.
 *
 * $side 'student' wears the --s- tokens (students and parents), 'staff' the
 * staff tokens: the --s- tokens are defined on staff pages too, so a staff
 * window must never fall back to them (assets/css/signin-news.css).
 *
 * @param array{items:list<array>,more:int} $news from SignInNews::take()
 * @param string $allUrl  the inbox or the full list of notifications
 * @param string $seenUrl the page that marks it seen (POST, token)
 * @param string $back    this page, for "Got it" without script
 */
function signin_news_window(array $news, string $side, string $allUrl, string $seenUrl, string $back): void
{
    if (!$news['items']) {
        return;
    }
    $staff = $side === 'staff';
    $n = count($news['items']) + (int)$news['more'];
    $btn = $staff ? 'btn' : 's-btn quiet';
    $main = $staff ? 'btn btn-primary' : 's-btn';
    ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/signin-news.css')) ?>">
    <dialog class="sn sn-<?= $staff ? 'staff' : 'student' ?>" id="signin-news" open aria-labelledby="sn-title">
        <div class="sn-head">
            <p class="sn-kicker">Since you were last here</p>
            <h2 id="sn-title"><?= $n ?> new <?= $n === 1 ? 'thing' : 'things' ?> for you</h2>
        </div>
        <ul class="sn-list">
            <?php foreach ($news['items'] as $it):
                $ts = (int)strtotime((string)$it['at']);
                $when = date('Y-m-d', $ts) === date('Y-m-d') ? 'Today, ' . date('g:i a', $ts) : date('j M, g:i a', $ts);
                $kind = $staff ? '' : (Inbox::LABELS[$it['key']] ?? '');
                // A notice's title is already "Notice": the label would say it twice.
                if (strcasecmp($kind, trim((string)$it['title'])) === 0) {
                    $kind = '';
                } ?>
                <li><a href="<?= e(url((string)$it['link'])) ?>">
                    <span class="sn-top">
                        <span><?php if ($kind !== ''): ?><span class="sn-kind"><?= e($kind) ?></span><?php endif; ?><b><?= e((string)$it['title']) ?></b></span>
                        <span class="sn-when"><?= e($when) ?></span>
                    </span>
                    <span class="sn-text"><?= e((string)$it['text']) ?></span>
                </a></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($news['more'] > 0): ?>
            <p class="sn-more">And <?= (int)$news['more'] ?> more under See all.</p>
        <?php endif; ?>
        <div class="sn-foot">
            <a class="<?= $btn ?> sn-all" href="<?= e($allUrl) ?>">See all</a>
            <form method="dialog"><button type="submit" class="<?= $btn ?>" title="Close now; it shows again the next time you sign in">Later</button></form>
            <form method="post" action="<?= e($seenUrl) ?>" data-sn-seen>
                <?= csrf_field() ?>
                <input type="hidden" name="back" value="<?= e($back) ?>">
                <button type="submit" class="<?= $main ?>" autofocus>Got it</button>
            </form>
        </div>
    </dialog>
    <script>
    (function () {
        var d = document.getElementById('signin-news');
        if (!d) return;
        if (typeof d.showModal === 'function') { d.close(); d.showModal(); d.scrollTop = 0; }
        var f = d.querySelector('form[data-sn-seen]');
        if (!f || !window.fetch || !window.FormData) return;
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            fetch(f.action, { method: 'POST', body: new FormData(f), headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) {
                    if (!r.ok) return;
                    // The counts beside the inbox and the bell are read now.
                    document.querySelectorAll('.s-bell-n, #nt-badge, a[href*="inbox.php"] .s-due, [data-inbox-count]').forEach(function (b) { b.hidden = true; });
                })
                .catch(function () {});
            if (typeof d.close === 'function') { d.close(); } else { d.removeAttribute('open'); }
        });
    })();
    </script>
    <?php
}
