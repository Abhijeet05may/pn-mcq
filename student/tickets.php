<?php
/**
 * The student's tickets (lib/Ticket.php, migration 086; decision F72): a
 * complaint or request to the office, with a category, and its answers. A
 * ticket a parent raised about them is the parent's and is not shown here.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/ticket_person.php';

Student::requireStudent();
Features::guard('tickets');
$sid = (int)Student::id();
if ($sid === 0 || !Ticket::ready()) {
    flash('Tickets are for students with an account. Sign in to raise one.', 'error');
    redirect('student/select.php');
}
$v = Ticket::studentViewer($sid);
$error = ticket_person_post($v, 'student/tickets.php');
$ticket = isset($_GET['id']) ? Ticket::find($v, (int)$_GET['id']) : null;
if (isset($_GET['id']) && !$ticket) {
    redirect('student/tickets.php');
}

student_shell_start($ticket ? (string)$ticket['subject'] : 'Tickets', 'tickets');
?>
<main class="s-main narrow">
    <div class="s-head">
        <h1>Tickets</h1>
        <p>A problem or a request for the office: fees, the app, classes, the building. The office answers here and you are emailed.</p>
    </div>
    <?php if ($ticket): ticket_person_one($v, $ticket, 'student/tickets.php', 'student/ticket_file.php', $error); else: ticket_person_list($v, 'student/tickets.php', null, $error); endif; ?>
</main>
<?php student_shell_end(); ?>
