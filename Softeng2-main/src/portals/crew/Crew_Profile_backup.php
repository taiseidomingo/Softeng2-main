
<?php
require_once '../../shared/config/session.php';
require_once '../../shared/config/connect.php';

// Protect the page: crew members only
if (
    ($_SESSION['role'] ?? '') !== 'crew' ||
    !isset($_SESSION['crew_id'])
) {
    header('Location: crew_login.php');
    exit;
}

$crewId = (int) $_SESSION['crew_id'];

$stmt = $conn->prepare(
    "SELECT id, name, email, contact, position,
            employment_type, work_status, is_active, created_at
     FROM crew_members
     WHERE id = ?
     LIMIT 1"
);

$stmt->bind_param('i', $crewId);
$stmt->execute();

$result = $stmt->get_result();
$crew = $result->fetch_assoc();

$stmt->close();

if (!$crew) {
    session_destroy();
    header('Location: crew_login.php');
    exit;
}

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$accountStatus = (int)$crew['is_active'] === 1
    ? 'Active'
    : 'Inactive';

$registeredDate = date(
    'F d, Y',
    strtotime($crew['created_at'])
);
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>My Profile | McSchedulEase</title>

<style>
* {
    box-sizing: border-box;
    font-family: Arial, sans-serif;
}

body {
    margin: 0;
    background: #f4f4f6;
    color: #333;
}

.header {
    background: #701C2C;
    color: white;
    padding: 22px 30px;
}

.header h2 {
    margin: 0;
}

.container {
    max-width: 900px;
    margin: 35px auto;
    padding: 20px;
}

.profile-card {
    background: white;
    border-radius: 12px;
    padding: 30px;
    box-shadow: 0 3px 12px rgba(0,0,0,.08);
}

.profile-heading {
    border-bottom: 1px solid #ddd;
    padding-bottom: 18px;
    margin-bottom: 25px;
}

.profile-heading h2 {
    color: #701C2C;
    margin: 0 0 8px;
}

.profile-heading p {
    color: #777;
    margin: 0;
}

.profile-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 22px;
}

.field label {
    display: block;
    font-size: 12px;
    color: #777;
    margin-bottom: 7px;
    font-weight: bold;
    text-transform: uppercase;
}

.field .value {
    background: #f7f7f8;
    border-radius: 7px;
    padding: 13px;
    min-height: 44px;
    overflow-wrap: anywhere;
}

.status {
    color: #176b35;
    font-weight: bold;
}

.back {
    display: inline-block;
    margin-top: 25px;
    background: #701C2C;
    color: white;
    padding: 12px 20px;
    border-radius: 6px;
    text-decoration: none;
}

.back:hover {
    background: #4D101D;
}

@media(max-width: 600px) {
    .profile-grid {
        grid-template-columns: 1fr;
    }

    .container {
        margin: 15px auto;
    }
}
</style>
</head>

<body>

<header class="header">
    <h2>McSchedulEase | Crew Portal</h2>
</header>

<main class="container">

    <section class="profile-card">

        <div class="profile-heading">
            <h2>My Profile</h2>
            <p>View your registered crew information.</p>
        </div>

        <div class="profile-grid">

            <div class="field">
                <label>Crew ID</label>
                <div class="value"><?= h($crew['id']) ?></div>
            </div>

            <div class="field">
                <label>Full Name</label>
                <div class="value"><?= h($crew['name']) ?></div>
            </div>

            <div class="field">
                <label>Email Address</label>
                <div class="value"><?= h($crew['email']) ?></div>
            </div>

            <div class="field">
                <label>Contact Number</label>
                <div class="value"><?= h($crew['contact'] ?: 'Not provided') ?></div>
            </div>

            <div class="field">
                <label>Position</label>
                <div class="value"><?= h($crew['position']) ?></div>
            </div>

            <div class="field">
                <label>Employment Type</label>
                <div class="value"><?= h($crew['employment_type']) ?></div>
            </div>

            <div class="field">
                <label>Work Status</label>
                <div class="value"><?= h($crew['work_status']) ?></div>
            </div>

            <div class="field">
                <label>Account Status</label>
                <div class="value status"><?= h($accountStatus) ?></div>
            </div>

            <div class="field">
                <label>Date Registered</label>
                <div class="value"><?= h($registeredDate) ?></div>
            </div>

        </div>

        <a href="Crew_Dashboard.php" class="back">
            Back to Dashboard
        </a>

    </section>

</main>

</body>
</html>