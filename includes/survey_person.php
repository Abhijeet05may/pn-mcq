<?php
/**
 * A survey as a student or a parent answers it (lib/Survey.php), shared by
 * student/surveys.php and parent/surveys.php: the list of open surveys and
 * one survey's form. Styled with the --s- tokens of the student pages.
 */
declare(strict_types=1);

/** @param list<array> $list Survey::forStudent() / forParent() */
function survey_person_list(array $list, string $page): void
{
    ?>
    <?php if (!$list): ?>
        <section class="s-card"><p class="s-muted">No survey is open for you. When the institute asks for your view, it shows here and you are emailed.</p></section>
    <?php endif; ?>
    <?php foreach ($list as $s): ?>
        <section class="s-card sv-row">
            <div>
                <h2 style="margin: 0 0 4px;"><?= e((string)$s['title']) ?></h2>
                <p class="s-small s-muted" style="margin: 0;"><?= isset($s['child']) ? 'About ' . e((string)$s['child']) . "'s batch · " : '' ?><?= $s['closes_at'] ? 'Open until ' . e(fmt_datetime((string)$s['closes_at'])) : 'Open' ?></p>
            </div>
            <?php if ((int)$s['answered']): ?>
                <span class="s-pill ok">Answered, thank you</span>
            <?php else: ?>
                <a class="s-btn sm" href="<?= e(url($page . '?id=' . (int)$s['id'])) ?>">Answer</a>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <style>.sv-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }</style>
    <?php
}

/** One survey's form. $old: what was sent, kept after a mistake. */
function survey_person_form(array $s, array $questions, string $page, array $old, ?string $error): void
{
    ?>
    <style>
        .sv-q { border: 0; padding: 0; margin: 0 0 18px; }
        .sv-q legend { font-weight: 600; margin-bottom: 8px; }
        .sv-scale { display: flex; flex-wrap: wrap; gap: 6px; }
        .sv-scale label { position: relative; }
        .sv-scale input { position: absolute; opacity: 0; inset: 0; }
        .sv-scale span { display: inline-flex; align-items: center; justify-content: center; min-width: 40px; height: 40px; padding: 0 8px; border: 1px solid var(--s-line); border-radius: 10px; background: var(--s-card); color: var(--s-ink); cursor: pointer; font-variant-numeric: tabular-nums; }
        .sv-scale input:checked + span { background: var(--s-primary); border-color: var(--s-primary); color: var(--s-on-primary); font-weight: 700; }
        .sv-scale input:focus-visible + span { outline: 2px solid var(--s-primary); outline-offset: 2px; }
        .sv-ends { display: flex; justify-content: space-between; font-size: 12px; color: var(--s-ink-dim); max-width: 560px; margin-top: 4px; }
    </style>
    <section class="s-card">
        <h2 style="margin: 0 0 6px;"><?= e((string)$s['title']) ?></h2>
        <?php if ($s['intro']): ?><p class="s-muted" style="white-space: pre-line;"><?= e((string)$s['intro']) ?></p><?php endif; ?>
        <div class="s-note">Your answers are anonymous: the institute sees only what everyone said together, from <?= Survey::MIN_SHOW ?> answers on, never who said what.</div>
        <?php if ($error): ?><div class="s-note bad"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="<?= e(url($page . '?id=' . (int)$s['id'])) ?>" style="margin-top: 14px;">
            <?= csrf_field() ?>
            <?php foreach ($questions as $q):
                $name = 'q' . (int)$q['id'];
                $cur = (string)($old[$name] ?? ''); ?>
                <fieldset class="sv-q">
                    <legend><?= e((string)$q['prompt']) ?></legend>
                    <?php if ($q['kind'] === 'text'): ?>
                        <textarea name="<?= e($name) ?>" class="s-input" maxlength="<?= Survey::TEXT_MAX ?>" rows="3" aria-label="<?= e((string)$q['prompt']) ?> (optional)"><?= e($cur) ?></textarea>
                        <span class="s-small s-muted">Optional. Please name nobody.</span>
                    <?php else:
                        [$lo, $hi] = $q['kind'] === 'nps' ? [0, 10] : [1, 5]; ?>
                        <div class="sv-scale">
                            <?php for ($n = $lo; $n <= $hi; $n++): ?>
                                <label><input type="radio" name="<?= e($name) ?>" value="<?= $n ?>" <?= $cur === (string)$n ? 'checked' : '' ?> required><span><?= $n ?></span></label>
                            <?php endfor; ?>
                        </div>
                        <div class="sv-ends"><span><?= $q['kind'] === 'nps' ? 'Not at all' : 'Poor' ?></span><span><?= $q['kind'] === 'nps' ? 'Certainly' : 'Very good' ?></span></div>
                    <?php endif; ?>
                </fieldset>
            <?php endforeach; ?>
            <button type="submit" class="s-btn">Send my answers</button>
            <a class="s-btn quiet" href="<?= e(url($page)) ?>">Back</a>
        </form>
    </section>
    <?php
}
