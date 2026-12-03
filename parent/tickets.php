<?php
/**
 * The parent's tickets (lib/Ticket.php, migration 086; decision F72): a
 * complaint or request to the office about one of their children, and its
 * answers. Only their own tickets; the child does not see them.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/parent_shell.php';
require_once __DIR__ . '/../includes/ticket_person.php';

$parent = Guardian::requireParent();
Features::guard('tickets');
$children = Guardian::children((int)$parent['id']);
if (!$children || !Ticket::ready()) {
    redirect('parent/index.php');
}
$v = Ticket::parentViewer($parent);
$error = ticket_person_post($v, 'parent/tickets.php');
$ticket = isset($_GET['id']) ? Ticket::find($v, (int)$_GET['id']) : null;
if (isset($_GET['id']) && !$ticket) {
    redirect('parent/tickets.php');
}

parent_open('Tickets', $parent, $children, (int)$children[0]['id'], 'tickets');
?>
<h1 style="margin: 0;">Tickets</h1>
<p class="s-muted" style="margin: 0;">A problem or a request for the office about your child: fees, classes, the app, the building. The office answers here and you are emailed.</p>
<?php if ($ticket): ticket_person_one($v, $ticket, 'parent/tickets.php', 'parent/ticket_file.php', $error); else: ticket_person_list($v, 'parent/tickets.php', $children, $error); endif; ?>
<?php parent_close(); ?>
