<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_role('support_staff');
$message = '';
$error = '';
$statuses = ['Open', 'Assigned', 'Resolved', 'Closed'];
$categories = ['No internet', 'Slow speed', 'Billing concern', 'Intermittent', 'Router issue'];
$priorities = ['High', 'Medium', 'Low'];
$technicians = $pdo->query(
    "SELECT user_id, full_name
     FROM users
     WHERE role = 'technician'
     ORDER BY full_name"
)->fetchAll();
$selectedCustomerName = '';
$selectedServiceAddress = '';
$selectedTechnicianId = '';
$selectedCategory = '';
$selectedPriority = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_ticket') {
    verify_csrf();
    $customerName = trim((string)($_POST['customer_name'] ?? ''));
    $serviceAddress = trim((string)($_POST['service_address'] ?? ''));
    $technicianInput = trim((string)($_POST['technician_id'] ?? ''));
    $technicianId = $technicianInput === '' ? null : filter_var($technicianInput, FILTER_VALIDATE_INT);
    $category = (string)($_POST['category'] ?? '');
    $priority = (string)($_POST['priority'] ?? '');
    $selectedCustomerName = $customerName;
    $selectedServiceAddress = $serviceAddress;
    $selectedTechnicianId = $technicianInput;
    $selectedCategory = $category;
    $selectedPriority = $priority;

    if (preg_match('/^.{1,100}$/us', $customerName) !== 1) {
        $error = 'Enter a subscriber name of up to 100 characters.';
    } elseif ($serviceAddress !== '' && preg_match('/^.{1,255}$/us', $serviceAddress) !== 1) {
        $error = 'Service address must be no more than 255 characters.';
    } elseif ($technicianId === false || ($technicianId !== null && !in_array((string)$technicianId, array_map('strval', array_column($technicians, 'user_id')), true))) {
        $error = 'Select a valid technician or leave the ticket unassigned.';
    } elseif (!in_array($category, $categories, true)) {
        $error = 'Select a valid complaint category.';
    } elseif (!in_array($priority, $priorities, true)) {
        $error = 'Select a valid ticket priority.';
    } else {
        try {
            $pdo->beginTransaction();
            $customerId = null;
            if ($serviceAddress === '') {
                $stmt = $pdo->prepare(
                    "SELECT user_id
                     FROM users
                     WHERE role = 'subscriber' AND full_name = ?
                     ORDER BY user_id"
                );
                $stmt->execute([$customerName]);
                $matchingCustomers = $stmt->fetchAll();
                if (count($matchingCustomers) === 1) {
                    $customerId = (int)$matchingCustomers[0]['user_id'];
                } elseif (count($matchingCustomers) > 1) {
                    $error = 'More than one subscriber has that name. Enter the service address to select the right subscriber.';
                } else {
                    $error = 'No subscriber with that name exists. Enter a service address to create a new subscriber.';
                }
            } else {
                $stmt = $pdo->prepare(
                    "SELECT user_id
                     FROM users
                     WHERE role = 'subscriber' AND full_name = ? AND service_address = ?
                     ORDER BY user_id
                     LIMIT 1"
                );
                $stmt->execute([$customerName, $serviceAddress]);
                $existingCustomerId = $stmt->fetchColumn();
                if ($existingCustomerId !== false) {
                    $customerId = (int)$existingCustomerId;
                } else {
                    $stmt = $pdo->prepare(
                        "INSERT INTO users (role, full_name, service_address)
                         VALUES ('subscriber', ?, ?)"
                    );
                    $stmt->execute([$customerName, $serviceAddress]);
                    $customerId = (int)$pdo->lastInsertId();
                }
            }

            if ($error !== '') {
                $pdo->rollBack();
            } else {
                $ticketId = 'TK-' . strtoupper(bin2hex(random_bytes(6)));
                $status = $technicianId === null ? 'Open' : 'Assigned';
                $stmt = $pdo->prepare(
                    'INSERT INTO tickets
                        (ticket_id, customer_id, technician_id, category, priority, status, opened_date)
                     VALUES (?, ?, ?, ?, ?, ?, CURRENT_DATE)'
                );
                $stmt->execute([$ticketId, $customerId, $technicianId, $category, $priority, $status]);
                $pdo->commit();
                $message = 'Ticket ' . $ticketId . ' was created successfully.';
                $selectedCustomerName = '';
                $selectedServiceAddress = '';
                $selectedTechnicianId = '';
                $selectedCategory = '';
                $selectedPriority = '';
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Ticket creation failed: ' . $e->getMessage());
            $error = 'Ticket could not be created. Check the selected values and try again.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    verify_csrf();
    $ticketId = trim((string)($_POST['ticket_id'] ?? ''));
    $status = trim((string)($_POST['status'] ?? ''));
    $summary = trim((string)($_POST['resolution_summary'] ?? ''));
    $ticketCheck = $pdo->prepare('SELECT ticket_id FROM tickets WHERE ticket_id = ?');
    $ticketCheck->execute([$ticketId]);
    if (!$ticketCheck->fetch()) {
        $error = 'The selected ticket could not be found.';
    } elseif (!in_array($status, $statuses, true)) {
        $error = 'Please select a valid ticket status.';
    } elseif ($status === 'Closed' && $summary === '') {
        $error = 'A resolution summary is required before closing a ticket.';
    } else {
        $stmt = $pdo->prepare(
            'UPDATE tickets
             SET status = ?, resolution_summary = ?
             WHERE ticket_id = ?'
        );
        $stmt->execute([$status, $summary === '' ? null : $summary, $ticketId]);
        $message = 'Ticket ' . $ticketId . ' was updated successfully.';
    }
}

$ticketCounts = array_fill_keys($statuses, 0);
foreach ($pdo->query('SELECT status, COUNT(*) AS total FROM tickets GROUP BY status')->fetchAll() as $row) {
    $ticketCounts[$row['status']] = (int)$row['total'];
}
$counts = [];
foreach ($statuses as $statusName) {
    $counts[] = ['status_name' => $statusName, 'total' => $ticketCounts[$statusName]];
}
$totalTickets = array_sum(array_map(static fn($row) => (int)$row['total'], $counts));
$tickets = $pdo->query(
    "SELECT t.ticket_id, customer.full_name AS customer_name, t.category AS category_name,
            t.priority AS priority_name, COALESCE(technician.full_name, 'Unassigned') AS technician_name,
            t.status AS status_name, t.opened_date, t.resolution_summary, t.status
     FROM tickets t
     JOIN users customer ON customer.user_id = t.customer_id
     LEFT JOIN users technician ON technician.user_id = t.technician_id
     ORDER BY t.opened_date DESC"
)->fetchAll();
$pageTitle = 'Support Staff Dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-heading">
  <div><span class="eyebrow">WORKSPACE / OVERVIEW</span><h1>Admin Dashboard</h1><p>Monitor customer complaints and keep every resolution moving.</p></div>
  <div class="heading-meta"><span class="live-indicator"></span> SYSTEM OVERVIEW <span class="meta-divider">·</span> <?= date('M d, Y') ?></div>
</section>
<?php if ($message): ?><div class="alert success"><span class="alert-icon">✓</span><?= e($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert error"><span class="alert-icon">!</span><?= e($error) ?></div><?php endif; ?>
<section class="panel">
  <div class="panel-heading"><div><span class="eyebrow">NEW COMPLAINT</span><h2>Create a ticket</h2><p>Enter the subscriber name and complaint details, then optionally assign a technician.</p></div></div>
  <form method="post" class="toolbar">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="create_ticket">
    <label class="filter-box"><span>SUBSCRIBER NAME</span><input name="customer_name" value="<?= e($selectedCustomerName) ?>" required maxlength="100" autocomplete="name" placeholder="Enter subscriber name"></label>
    <label class="filter-box"><span>SERVICE ADDRESS</span><input name="service_address" value="<?= e($selectedServiceAddress) ?>" maxlength="255" autocomplete="street-address" placeholder="Required for a new subscriber"></label>
    <label class="filter-box"><span>CATEGORY</span><select name="category" required><option value="">Choose category</option><?php foreach ($categories as $categoryOption): ?><option value="<?= e($categoryOption) ?>" <?= $selectedCategory === $categoryOption ? 'selected' : '' ?>><?= e($categoryOption) ?></option><?php endforeach; ?></select></label>
    <label class="filter-box"><span>PRIORITY</span><select name="priority" required><option value="">Choose priority</option><?php foreach ($priorities as $priorityOption): ?><option value="<?= e($priorityOption) ?>" <?= $selectedPriority === $priorityOption ? 'selected' : '' ?>><?= e($priorityOption) ?></option><?php endforeach; ?></select></label>
    <label class="filter-box"><span>TECHNICIAN</span><select name="technician_id"><option value="">Leave unassigned</option><?php foreach ($technicians as $technician): ?><option value="<?= (int)$technician['user_id'] ?>" <?= $selectedTechnicianId === (string)$technician['user_id'] ? 'selected' : '' ?>><?= e($technician['full_name']) ?></option><?php endforeach; ?></select></label>
    <button type="submit">Create ticket</button>
  </form>
</section>
<section class="stats-grid" aria-label="Ticket statistics">
  <article class="stat-card stat-total"><div class="stat-top"><span class="stat-label">ALL TICKETS</span><span class="stat-icon">▦</span></div><strong><?= $totalTickets ?></strong><span class="stat-foot">Total complaint records</span></article>
  <?php foreach ($counts as $count): ?>
    <article class="stat-card"><div class="stat-top"><span class="stat-label"><?= e(strtoupper($count['status_name'])) ?></span><span class="stat-icon">◦</span></div><strong><?= (int)$count['total'] ?></strong><span class="stat-foot">Tickets in this status</span></article>
  <?php endforeach; ?>
</section>
<section class="panel table-panel">
  <div class="panel-heading"><div><span class="eyebrow">TICKET MANAGEMENT</span><h2>Complaint tickets</h2><p>Review assignments, priorities, and ticket progress.</p></div><span class="record-count"><?= count($tickets) ?> RECORDS</span></div>
  <div class="toolbar"><label class="search-box"><span aria-hidden="true">⌕</span><input id="ticketSearch" type="search" placeholder="Search ticket, subscriber, issue..." aria-label="Search complaint tickets"></label><label class="filter-box"><span>STATUS</span><select id="statusFilter"><option value="">All statuses</option><?php foreach ($statuses as $st): ?><option value="<?= e(strtolower($st)) ?>"><?= e($st) ?></option><?php endforeach; ?></select></label></div>
  <div class="table-wrap"><table class="data-table" id="ticketsTable">
    <thead><tr><th>TICKET</th><th>SUBSCRIBER</th><th>ISSUE / PRIORITY</th><th>TECHNICIAN</th><th>STATUS</th><th>OPENED</th><th>UPDATE TICKET</th></tr></thead>
    <tbody>
    <?php foreach ($tickets as $ticket): ?>
      <tr data-status="<?= e(strtolower($ticket['status_name'])) ?>">
        <td><strong class="ticket-id"><?= e($ticket['ticket_id']) ?></strong></td>
        <td><strong><?= e($ticket['customer_name']) ?></strong><small class="cell-sub">Customer</small></td>
        <td><strong><?= e($ticket['category_name']) ?></strong><small class="cell-sub">Priority: <?= e($ticket['priority_name']) ?></small></td>
        <td><?= e($ticket['technician_name']) ?></td>
        <td><span class="status-pill status-<?= e(strtolower(str_replace(' ', '-', $ticket['status_name']))) ?>"><?= e($ticket['status_name']) ?></span></td>
        <td><?= e($ticket['opened_date']) ?></td>
        <td><form method="post" class="update-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_status"><input type="hidden" name="ticket_id" value="<?= e($ticket['ticket_id']) ?>"><select name="status" aria-label="Status for <?= e($ticket['ticket_id']) ?>"><?php foreach ($statuses as $st): ?><option value="<?= e($st) ?>" <?= $ticket['status'] === $st ? 'selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?></select><input name="resolution_summary" placeholder="Leave blank to clear; required to close" value="<?= e($ticket['resolution_summary']) ?>" aria-label="Resolution summary for <?= e($ticket['ticket_id']) ?>"><button type="submit" class="button-small">Save</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table><p id="emptySearch" class="empty-state" hidden>No tickets match your search.</p></div>
</section>
<script>
(() => {
 const search = document.getElementById('ticketSearch');
 const filter = document.getElementById('statusFilter');
 const rows = [...document.querySelectorAll('#ticketsTable tbody tr')];
 const empty = document.getElementById('emptySearch');
 function applyFilters() {
   const q = search.value.trim().toLowerCase(); const status = filter.value;
   let visible = 0;
   rows.forEach(row => { const match = row.innerText.toLowerCase().includes(q) && (!status || row.dataset.status === status); row.hidden = !match; if (match) visible++; });
   empty.hidden = visible !== 0;
 }
 search.addEventListener('input', applyFilters); filter.addEventListener('change', applyFilters);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
