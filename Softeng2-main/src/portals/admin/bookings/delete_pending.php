<?php
// Old delete link: asks for confirmation in Bookings.php instead of deleting on a GET request.
require_once __DIR__ . '/../../../shared/config/session.php';
$id = (int)($_GET['deleteid'] ?? 0);
header('Location: Bookings.php?type=pending' . ($id > 0 ? '&mode=view&id=' . $id . '&message=' . urlencode('Use Delete in the list to remove this booking.') : ''));
exit();
