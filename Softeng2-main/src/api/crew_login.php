
<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function respond($statusCode, $data)
{
    http_response_code($statusCode);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

require_once __DIR__ . '/../shared/config/connect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        respond(400, [
            'success' => false,
            'message' => 'Invalid request data.'
        ]);
    }

    $email = trim($input['email'] ?? '');
    $password = $input['password'] ?? '';

    if (!is_string($password) || $email === '' || $password === '') {
        respond(400, [
            'success' => false,
            'message' => 'Please enter your email and password.'
        ]);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(400, [
            'success' => false,
            'message' => 'Please enter a valid email address.'
        ]);
    }

    // Find crew account
    $stmt = $conn->prepare(
        "SELECT id, name, email, password, position, is_active
         FROM crew_members
         WHERE email = ?
         LIMIT 1"
    );

    $stmt->bind_param('s', $email);
    $stmt->execute();

    $result = $stmt->get_result();
    $crew = $result->fetch_assoc();

    $stmt->close();

    // Verify credentials
    if (
        !$crew ||
        !password_verify($password, $crew['password'])
    ) {
        respond(401, [
            'success' => false,
            'message' => 'Invalid email or password.'
        ]);
    }

    // Check account status
    if ((int)$crew['is_active'] !== 1) {
        respond(403, [
            'success' => false,
            'message' => 'Your account is inactive. Please contact your manager.'
        ]);
    }

    // Generate secure random API token
    $token = bin2hex(random_bytes(32));

    // Store only the SHA-256 hash of the token
    $tokenHash = hash('sha256', $token);

    // Token expires after 30 days
    $expiresAt = date('Y-m-d H:i:s', strtotime('+30 days'));

    $crewId = (int)$crew['id'];

    $tokenStmt = $conn->prepare(
        "INSERT INTO crew_api_tokens
         (crew_id, token_hash, expires_at)
         VALUES (?, ?, ?)"
    );

    $tokenStmt->bind_param(
        'iss',
        $crewId,
        $tokenHash,
        $expiresAt
    );

    $tokenStmt->execute();
    $tokenStmt->close();

    // Return token once to the mobile app
    respond(200, [
        'success' => true,
        'message' => 'Login successful.',
        'token' => $token,
        'expires_at' => $expiresAt,
        'crew' => [
            'id' => $crewId,
            'name' => $crew['name'],
            'email' => $crew['email'],
            'position' => $crew['position']
        ]
    ]);

} catch (Throwable $e) {
    error_log('Crew Login API Error: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'A system error occurred. Please try again.'
    ]);
}
