<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_role('technician');
$techId = $_SESSION['technician_id'] ?? '';
if (!$techId) { http_response_code(403); exit('This account is not linked to a technician record.'); }
$message = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $ticketId = trim((string)($_POST['ticket_id'] ?? ''));
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete_progress_note') {
        $progressId = filter_var($_POST['progress_id'] ?? '', FILTER_VALIDATE_INT);
        if ($progressId === false || $progressId < 1) {
            $error = 'Select a valid progress note.';
        } else {
            $stmt = $pdo->prepare(
                'DELETE pn
                 FROM progress_notes pn
                 JOIN tickets t ON t.ticket_id = pn.ticket_id
                 WHERE pn.progress_id = ?
                   AND pn.ticket_id = ?
                   AND pn.author_user_id = ?
                   AND t.technician_id = ?'
            );
            $stmt->execute([$progressId, $ticketId, $_SESSION['user_id'], $techId]);
            if ($stmt->rowCount() === 1) $message = 'Progress note deleted.';
            else $error = 'You can only delete your own notes from tickets assigned to your technician account.';
        }
    } elseif ($action === 'mark_fixed') {
        $check = $pdo->prepare('SELECT status FROM tickets WHERE ticket_id = ? AND technician_id = ?');
        $check->execute([$ticketId, $techId]);
        $ticket = $check->fetch();
        if (!$ticket) {
            $error = 'You can only mark tickets assigned to your technician account as fixed.';
        } elseif (in_array($ticket['status'], ['Resolved', 'Closed'], true)) {
            $error = 'This ticket is already resolved or closed.';
        } else {
            try {
                $stmt = $pdo->prepare('CALL sp_update_ticket_status(?, ?, ?)');
                $stmt->execute([$ticketId, 'Resolved', '']);
                $stmt->closeCursor();
                $message = 'Ticket marked as fixed for the admin.';
            } catch (PDOException $e) {
                error_log('Ticket fixed status update failed: ' . $e->getMessage());
                $error = 'Could not mark the ticket as fixed. Please try again.';
            }
        }
    } elseif ($action === 'add_progress_note') {
        $note = trim((string)($_POST['progress_note'] ?? ''));
        $check = $pdo->prepare('SELECT ticket_id FROM tickets WHERE ticket_id = ? AND technician_id = ?');
        $check->execute([$ticketId, $techId]);
        if (!$check->fetch()) $error = 'You can only add notes to tickets assigned to your technician account.';
        elseif ($note === '') $error = 'Progress note cannot be empty.';
        elseif (mb_strlen($note) > 5000) $error = 'Progress note must not exceed 5,000 characters.';
        else {
            $stmt = $pdo->prepare('CALL sp_add_progress_note(?, ?, ?)');
            $stmt->execute([$ticketId, $_SESSION['user_id'], $note]);
            $stmt->closeCursor();
            $message = 'Progress note added to ' . $ticketId . '.';
        }
    } else {
        $error = 'Invalid progress action.';
    }
}
$stmt = $pdo->prepare(
    "SELECT t.ticket_id, customer.full_name AS customer_name, customer.service_address,
            t.category AS category_name, t.priority AS priority_name, t.status AS status_name,
            fn_ticket_is_active(t.status) AS is_active, t.opened_date
     FROM tickets t
     JOIN users customer ON customer.user_id = t.customer_id
     WHERE t.technician_id = ?
     ORDER BY t.opened_date DESC"
);
$stmt->execute([$techId]);
$tickets = $stmt->fetchAll();
$noteStmt = $pdo->prepare('SELECT progress_id, author_user_id, progress_timestamp, progress_note FROM progress_notes WHERE ticket_id = ? ORDER BY progress_timestamp DESC');
$pageTitle = 'Technician Dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-heading"><div><span class="eyebrow">WORKSPACE / MY ASSIGNMENTS</span><h1>Technician workspace</h1><p>Track your assigned complaints and record troubleshooting progress.</p></div><div class="heading-meta"><span class="live-indicator"></span> <?= e($techId) ?></div></section>
<?php if ($message): ?><div class="alert success"><span class="alert-icon">✓</span><?= e($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert error"><span class="alert-icon">!</span><?= e($error) ?></div><?php endif; ?>
<section class="stats-grid tech-stats"><article class="stat-card stat-total"><div class="stat-top"><span class="stat-label">MY ASSIGNED TICKETS</span><span class="stat-icon">▦</span></div><strong><?= count($tickets) ?></strong><span class="stat-foot">Current ticket assignments</span></article><article class="stat-card"><div class="stat-top"><span class="stat-label">OPEN / ACTIVE</span><span class="stat-icon">◦</span></div><strong><?= count(array_filter($tickets, static fn($t) => (int)$t['is_active'] === 1)) ?></strong><span class="stat-foot">Awaiting completion</span></article></section>
<div class="section-heading"><div><span class="eyebrow">YOUR QUEUE</span><h2>Assigned complaints</h2></div><span class="record-count"><?= count($tickets) ?> TICKETS</span></div>
<?php if (!$tickets): ?><section class="panel empty-panel"><span class="empty-icon">✓</span><h2>You're all caught up</h2><p>No tickets are currently assigned to your account.</p></section><?php endif; ?>
<div class="ticket-grid">
<?php foreach ($tickets as $ticket): ?>
  <article class="panel ticket-card">
    <div class="ticket-card-head"><div><span class="eyebrow">COMPLAINT TICKET</span><h2><?= e($ticket['ticket_id']) ?></h2></div><span class="status-pill status-<?= e(strtolower(str_replace(' ', '-', $ticket['status_name']))) ?>"><?= e($ticket['status_name']) ?></span></div>
    <h3 class="issue-title"><?= e($ticket['category_name']) ?></h3>
    <div class="ticket-details"><div><span>SUBSCRIBER</span><strong><?= e($ticket['customer_name']) ?></strong></div><div><span>SERVICE ADDRESS</span><strong><?= e($ticket['service_address']) ?></strong></div><div><span>PRIORITY</span><strong><?= e($ticket['priority_name']) ?></strong></div><div><span>OPENED</span><strong><?= e($ticket['opened_date']) ?></strong></div></div>
    <form method="post" class="progress-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="ticket_id" value="<?= e($ticket['ticket_id']) ?>"><label for="note-<?= e($ticket['ticket_id']) ?>">Add troubleshooting progress</label><textarea id="note-<?= e($ticket['ticket_id']) ?>" name="progress_note" required maxlength="5000" rows="3" placeholder="Describe the troubleshooting steps taken..."></textarea><div class="form-foot"><small>Up to 5,000 characters</small><div class="progress-actions"><button type="submit" name="action" value="add_progress_note">Add progress <span aria-hidden="true">↗</span></button><?php if ((int)$ticket['is_active'] === 1): ?><button type="submit" name="action" value="mark_fixed" formnovalidate>Mark fixed</button><?php endif; ?></div></div></form>
    <details class="history-details"><summary>View progress history</summary><?php $noteStmt->execute([$ticket['ticket_id']]); $notes = $noteStmt->fetchAll(); ?><?php if (!$notes): ?><p class="muted">No progress notes have been added yet.</p><?php else: ?><ul class="notes"><?php foreach ($notes as $note): ?><li><div class="note-entry"><time><?= e($note['progress_timestamp']) ?></time><div class="note-text-row"><p><?= nl2br(e($note['progress_note'])) ?></p><?php if ((int)$note['author_user_id'] === (int)$_SESSION['user_id']): ?><form method="post" class="note-delete-form" onsubmit="return confirm('Delete this progress note?');"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_progress_note"><input type="hidden" name="ticket_id" value="<?= e($ticket['ticket_id']) ?>"><input type="hidden" name="progress_id" value="<?= (int)$note['progress_id'] ?>"><button type="submit" class="note-delete-button" title="Delete progress note" aria-label="Delete progress note">×</button></form><?php endif; ?></div></div></li><?php endforeach; ?></ul><?php endif; ?></details>
  </article>
<?php endforeach; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
