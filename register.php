<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';
$error = '';
$techs = $pdo->query(
    "SELECT user_id, full_name
     FROM users
     WHERE role = 'technician' AND username IS NULL
     ORDER BY full_name"
)->fetchAll();
$technicianMode = $techs ? 'existing' : 'new';
$technicianUserId = '';
$technicianName = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $technicianMode = (string)($_POST['technician_mode'] ?? '');
    $technicianUserId = (string)($_POST['technician_user_id'] ?? '');
    $technicianName = trim((string)($_POST['technician_name'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_.-]{4,50}$/', $username)) $error = 'Username must be 4–50 characters and use letters, numbers, dot, underscore, or hyphen.';
    elseif (strlen($password) < 10) $error = 'Password must contain at least 10 characters.';
    elseif (!in_array($technicianMode, ['existing', 'new'], true)) $error = 'Choose whether to use an existing technician record or create a new one.';
    elseif ($technicianMode === 'existing' && !in_array($technicianUserId, array_map('strval', array_column($techs, 'user_id')), true)) $error = 'Select a valid technician record.';
    elseif ($technicianMode === 'new' && preg_match('/^.{1,100}$/us', $technicianName) !== 1) $error = 'Enter a technician name of up to 100 characters.';
    else {
        try {
            $pdo->beginTransaction();
            if ($technicianMode === 'new') {
                $stmt = $pdo->prepare(
                    'INSERT INTO users (username, password_hash, role, full_name)
                     VALUES (?, ?, \'technician\', ?)'
                );
                $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $technicianName]);
                $pdo->commit();
                header('Location: login.php?registered=success'); exit;
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET username = ?, password_hash = ?
                     WHERE user_id = ? AND role = \'technician\' AND username IS NULL'
                );
                $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), (int)$technicianUserId]);
                if ($stmt->rowCount() !== 1) {
                    $pdo->rollBack();
                    $error = 'That technician record is already registered. Choose another record or create a new one.';
                } else {
                    $pdo->commit();
                    header('Location: login.php?registered=success'); exit;
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Registration failed. Username or technician account may already be registered.';
        }
    }
}
$pageTitle = 'Technician Registration';
require __DIR__ . '/includes/header.php';
?>
<section class="panel auth-panel"><div class="auth-brand"><span class="brand-mark">CR</span><h1>Technician registration</h1><p>Use an existing technician record or create a new one.</p></div>
<p class="info-note">Choose an unregistered technician profile or create a new one. Registration is available for technicians only. Support staff accounts are created through the one-time setup process.</p>
<?php if ($error): ?><p class="form-error"><?= e($error) ?></p><?php endif; ?>
<form method="post" class="auth-form">
<input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
<label>Username<input name="username" required minlength="4" maxlength="50" autocomplete="username" placeholder="Choose a username"></label>
<label>Password<input type="password" name="password" required minlength="10" autocomplete="new-password" placeholder="At least 10 characters"></label>
<label>Technician record option<select name="technician_mode" id="technician-mode" required>
<?php if ($techs): ?><option value="existing"<?= $technicianMode === 'existing' ? ' selected' : '' ?>>Use an existing record</option><?php endif; ?>
<option value="new"<?= $technicianMode === 'new' ? ' selected' : '' ?>>Create my own technician record</option>
</select></label>
<div id="existing-technician-field"<?= $technicianMode === 'existing' && $techs ? '' : ' hidden' ?>>
<label>Choose technician record<select name="technician_user_id"<?= $technicianMode === 'existing' && $techs ? ' required' : ' disabled' ?>>
<option value="">Choose your technician record</option>
<?php foreach ($techs as $tech): ?><option value="<?= (int)$tech['user_id'] ?>"<?= $technicianUserId === (string)$tech['user_id'] ? ' selected' : '' ?>><?= e($tech['full_name']) ?></option><?php endforeach; ?>
</select></label></div>
<div id="new-technician-field"<?= $technicianMode === 'new' ? '' : ' hidden' ?>>
<label>Your technician name<input name="technician_name" value="<?= e($technicianName) ?>" maxlength="100" placeholder="Enter your name"<?= $technicianMode === 'new' ? ' required' : ' disabled' ?>></label>
</div>
<button type="submit">Create technician account ↗</button></form>
<script>
const technicianMode = document.getElementById('technician-mode');
const existingTechnicianField = document.getElementById('existing-technician-field');
const newTechnicianField = document.getElementById('new-technician-field');
const existingTechnicianSelect = existingTechnicianField.querySelector('select');
const newTechnicianName = newTechnicianField.querySelector('input');
technicianMode.addEventListener('change', () => {
    const useExisting = technicianMode.value === 'existing';
    existingTechnicianField.hidden = !useExisting;
    existingTechnicianSelect.disabled = !useExisting;
    existingTechnicianSelect.required = useExisting;
    newTechnicianField.hidden = useExisting;
    newTechnicianName.disabled = useExisting;
    newTechnicianName.required = !useExisting;
});
</script>
<p class="auth-links"><a href="login.php">← Back to sign in</a></p></section>
<?php require __DIR__ . '/includes/footer.php'; ?>
