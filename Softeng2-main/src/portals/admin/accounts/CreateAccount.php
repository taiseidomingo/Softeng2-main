<?php
require_once '../../../shared/config/session.php';
mcse_require_admin();
require_once '../../../shared/config/connect.php';

$error = '';
$name = '';
$email = '';
$contact = '';
$role = 'manager';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['Name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $contact = trim($_POST['Contact'] ?? '');
    $password = $_POST['Password'] ?? '';
    $role = (($_POST['role'] ?? 'manager') === 'admin') ? 'admin' : 'manager';

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $error = 'Please provide a name, valid email, and password.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } else {
        $check = $conn->prepare('SELECT id FROM admin WHERE email = ? LIMIT 1');
        $check->bind_param('s', $email);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $error = 'An administrator with that email already exists.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare(
                'INSERT INTO admin (Name, email, Contact, Password, role) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('sssss', $name, $email, $contact, $hash, $role);
            $stmt->execute();
            $stmt->close();

            header('Location: Admin%20Account.php');
            exit();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create Admin Account | McSchedulEase</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            padding: 32px;
            font-family: Arial, Helvetica, sans-serif;
            color: #30262A;
            background: linear-gradient(rgba(20, 10, 15, .45), rgba(20, 10, 15, .45)),
                url('../../../assets/image/loginbg.jpg') center/cover fixed no-repeat;
        }
        .card {
            width: min(620px, 100%);
            margin: 40px auto;
            padding: 28px;
            background: rgba(255, 255, 255, .92);
            border-top: 5px solid #701C2C;
            border-radius: 12px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, .2);
        }
        h1 { margin-top: 0; color: #701C2C; }
        label { display: block; margin: 16px 0 6px; font-weight: 700; }
        input, select {
            width: 100%;
            padding: 11px;
            border: 1px solid #c9bec1;
            border-radius: 6px;
        }
        .error { padding: 10px; color: #701C2C; background: #ffe2e2; border-radius: 6px; }
        .actions { display: flex; gap: 10px; margin-top: 24px; }
        .button {
            display: inline-block;
            padding: 11px 16px;
            border: 0;
            border-radius: 6px;
            color: white;
            background: #701C2C;
            text-decoration: none;
            cursor: pointer;
        }
        .secondary { color: #701C2C; background: #f5c542; }
    </style>
</head>
<body>
    <main class="card">
        <h1>Create Admin Account</h1>
        <?php if ($error !== ''): ?>
            <p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <form method="post">
            <label for="Name">Name</label>
            <input id="Name" name="Name" value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" required>

            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>

            <label for="Contact">Contact</label>
            <input id="Contact" name="Contact" value="<?= htmlspecialchars($contact, ENT_QUOTES, 'UTF-8') ?>">

            <label for="Password">Password</label>
            <input id="Password" type="password" name="Password" minlength="8" required>

            <label for="role">Role</label>
            <select id="role" name="role">
                <option value="manager"<?= $role === 'manager' ? ' selected' : '' ?>>Manager (runs schedules and crew)</option>
                <option value="admin"<?= $role === 'admin' ? ' selected' : '' ?>>Admin (can also manage accounts)</option>
            </select>

            <div class="actions">
                <button class="button" type="submit">Create Account</button>
                <a class="button secondary" href="Admin%20Account.php">Cancel</a>
            </div>
        </form>
    </main>
</body>
</html>
