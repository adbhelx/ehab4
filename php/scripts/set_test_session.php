<?php
// Helper to set a test session for local verification and redirect to dashboards
session_start();
// Example test values
$_SESSION['full_name'] = 'علي عبدالله';
$_SESSION['user_name'] = 'ali';
$_SESSION['user_type'] = 'employer'; // job_seeker | employer | admin
$_SESSION['avatar_url'] = 'https://via.placeholder.com/150?text=%D8%B9';

// Redirect to employer dashboard (adjust if needed)
$redirect = '../../pages/dashboard/employer/index.php';
if (!file_exists(__DIR__ . '/../../pages/dashboard/employer/index.php')) {
    $redirect = '/fursa/pages/dashboard/employer/index.php';
}

header('Location: ' . $redirect);
exit;
