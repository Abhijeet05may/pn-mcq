<?php
/**
 * One class as a student sees it (2.9.0): the Classes page (student/classes.php)
 * and the dashboard's Today's classes draw it from here, so the two never
 * say different things. Where a class stands is Timetable::stage(); a class
 * comes from Timetable::forStudent(). Styles: assets/css/student-classes.css.
 */

/**
 * The words and pill for where a class stands, for a student.
 *
 * @return array{0:string,1:string} label ('' for none) and pill class
 */
function class_stage_pill(array $c, ?int $now = null): array
{
    $now ??= time();
    $stage = Timetable::stage($c, $now);
    $today = $c['date'] === date('Y-m-d', $now);
    return match ($stage) {
        'holiday' => ['Holiday', ''],
        'cancelled' => ['Cancelled', 'bad'],
        'done' => ['Done', ''],
        'now' => ['On now', 'live'],
        'soon' => ['Starts in ' . max(1, (int)ceil((strtotime($c['date'] . ' ' . $c['starts_at']) - $now) / 60)) . ' min', 'live'],
        'over' => ['Over', ''],
        default => [$today ? 'Later today' : '', ''],
    };
}

/** "9:30 am – 10:30 am" */
function class_times(array $c): string
{
    return Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at']);
}

/** Who takes the class: the substitute when there is one. */
function class_teacher(array $c): string
{
    if (!empty($c['cover_name'])) {
        return $c['cover_name'] . ' (substitute)';
    }
    return (string)($c['teacher_name'] ?? '');
}

/**
 * One class.
 *
 * @param array{marks?:array<int,string>,batch?:bool,date?:bool,notes?:array<int,array>} $o
 *        marks: Attendance::studentMarks(); batch: name the batch; date: print the day too;
 *        notes: ClassNotes::forClasses() (migration 099), the teacher's notes on each
 */
function class_card(array $c, array $o = []): string
{
    $now = time();
    [$label, $pill] = class_stage_pill($c, $now);
    $stage = Timetable::stage($c, $now);
    $meta = array_filter([
        class_teacher($c),
        !empty($c['room']) ? 'Room ' . $c['room'] : '',
        !empty($o['batch']) ? (string)$c['batch_name'] : '',
        !empty($c['extra']) ? 'Extra class' : '',
    ]);
    $h = '<article class="cl-card is-' . e($stage) . '" id="cl-' . e($c['key']) . '">';
    $h .= '<div class="cl-time">';
    if (!empty($o['date'])) {
        $h .= '<span class="cl-day">' . e(date('D j M', (int)strtotime($c['date']))) . '</span>';
    }
    $h .= '<b>' . e(Timetable::time($c['starts_at'])) . '</b><small>to ' . e(Timetable::time($c['ends_at'])) . '</small></div>';
    $h .= '<div class="cl-body"><div class="cl-top"><b class="cl-subj">' . e((string)($c['subject_name'] ?? 'Class')) . '</b>';
    if ($label !== '') {
        $h .= '<span class="s-pill ' . e($pill) . '">' . e($label) . '</span>';
    }
    $mark = $c['session_id'] !== null ? ($o['marks'][$c['session_id']] ?? null) : null;
    if ($mark !== null && isset(Attendance::STATUS[$mark])) {
        $h .= '<span class="s-pill ' . ($mark === 'absent' ? 'bad' : ($mark === 'excused' ? '' : 'ok')) . '">You: ' . e(Attendance::STATUS[$mark]) . '</span>';
    }
    $h .= '</div>';
    if ($meta) {
        $h .= '<div class="cl-meta">' . e(implode(' · ', $meta)) . '</div>';
    }
    if ($c['status'] === 'done') {
        $taught = implode(' · ', array_filter([(string)($c['chapter_name'] ?? ''), (string)($c['topic'] ?? '')]));
        $h .= '<div class="cl-taught"><span>Taught</span> ' . e($taught !== '' ? $taught : 'Marked as taught') . '</div>';
    }
    if (!empty($c['note'])) {
        $h .= '<div class="cl-note">' . e((string)$c['note']) . '</div>';
    }
    $cn = $c['session_id'] !== null ? ($o['notes'][$c['session_id']] ?? null) : null;
    if ($cn) {
        $h .= class_notes_block($cn);
    }
    if (Timetable::liveOpen($c, $now)) {
        $h .= '<a class="s-btn cl-join" href="' . e((string)$c['live_link']) . '" target="_blank" rel="noopener noreferrer">Join live class</a>';
    } elseif (!empty($c['live_link']) && $c['status'] === 'scheduled' && strtotime($c['date'] . ' ' . $c['ends_at']) > $now) {
        $h .= '<div class="cl-hint">Live class: the link opens ' . Timetable::LIVE_BEFORE_MIN . ' minutes before it starts.</div>';
    }
    return $h . '</div></article>';
}

/**
 * A class's notes from its teacher (lib/ClassNotes.php): the words, and each
 * photo or PDF as a link that opens it. Students only; parents never see them.
 */
function class_notes_block(array $n): string
{
    $h = '<div class="cl-notes"><div class="cl-notes-h"><span>Class notes</span>';
    if (!empty($n['updated_at'])) {
        $h .= '<small>' . e(class_day_word(substr((string)$n['updated_at'], 0, 10))) . ', ' . e(date('g:i a', (int)strtotime((string)$n['updated_at']))) . '</small>';
    }
    $h .= '</div>';
    if (!empty($n['body'])) {
        $h .= '<p class="cl-notes-t">' . nl2br(e((string)$n['body'])) . '</p>';
    }
    if ($n['files']) {
        $h .= '<ul class="cl-files">';
        foreach ($n['files'] as $i => $f) {
            $href = url('student/class_note_file.php?n=' . (int)$n['id'] . '&i=' . (int)$i);
            $kind = $f['ext'] === 'pdf' ? 'PDF' : 'Photo';
            $h .= '<li><a href="' . e($href) . '" target="_blank" rel="noopener"><span class="cl-file-k">' . $kind . '</span>' . e((string)$f['name']) . '</a></li>';
        }
        $h .= '</ul>';
    }
    return $h . '</div>';
}

/**
 * The next class still to come after today, within $days, for "No class today".
 */
function class_next_after_today(int $sid, int $days = 14): ?array
{
    $from = date('Y-m-d', strtotime('+1 day'));
    foreach (Timetable::forStudent($sid, $from, date('Y-m-d', strtotime("+$days days"))) as $c) {
        if ($c['status'] !== 'cancelled') {
            return $c;
        }
    }
    return null;
}

/** "Tomorrow" or "Fri 12 Dec" */
function class_day_word(string $date): string
{
    return match ($date) {
        date('Y-m-d') => 'Today',
        date('Y-m-d', strtotime('+1 day')) => 'Tomorrow',
        date('Y-m-d', strtotime('-1 day')) => 'Yesterday',
        default => date('D j M', (int)strtotime($date)),
    };
}

/**
 * The tabs over the Classes page and the week's timetable.
 */
function classes_tabs(string $current, int $todayLeft = 0): string
{
    $tabs = [
        'today' => ['Today', url('student/classes.php'), $todayLeft],
        'coming' => ['Coming', url('student/classes.php?tab=coming'), 0],
        'past' => ['Past', url('student/classes.php?tab=past'), 0],
        'cancelled' => ['Cancelled', url('student/classes.php?tab=cancelled'), 0],
        'week' => ['Week & syllabus', url('student/timetable.php'), 0],
    ];
    $out = '<nav class="s-tabs cl-tabs" aria-label="Classes">';
    foreach ($tabs as $k => [$label, $href, $n]) {
        $out .= '<a href="' . e($href) . '"' . ($k === $current ? ' aria-current="page"' : '') . '>' . e($label)
            . ($n > 0 ? ' <span class="s-tab-n" title="' . $n . ' still to come today">' . $n . '</span>' : '') . '</a>';
    }
    return $out . '</nav>';
}
