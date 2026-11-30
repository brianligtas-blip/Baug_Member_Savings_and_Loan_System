<?php

/*
|--------------------------------------------------------------------------
| BAUG SYSTEM - SECURITY MONITORING SCRIPT
|--------------------------------------------------------------------------
| Scans the last 24 hours of activity logs.
| Detects suspicious activity and records security flags.
| Run using: php scripts/monitor.php
*/

// Allow execution only through the command line.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Page Not Found');
}

// Load database connection and shared security settings.
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

// Use Philippine time.
date_default_timezone_set('Asia/Manila');

// Load existing security settings.
$settings = security_settings();

// Define monitoring period.
$scanStartedAt = date('Y-m-d H:i:s');
$scanStart = date('Y-m-d H:i:s', strtotime('-24 hours'));
$today = date('Y-m-d');

// Get the IP failure threshold from existing settings.
$ipThreshold = (int) $settings['ip_threshold'];

// Retrieve activity events from the last 24 hours.
$stmt = $pdo->prepare("
    SELECT
        id,
        event_type,
        username_typed,
        user_id,
        ip_address,
        created_at
    FROM activity_log
    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
    ORDER BY created_at ASC
");

$stmt->execute();

$events = $stmt->fetchAll();

// Count scanned events.
$scannedEventCount = count($events);

// Store detected findings and report counters.
$findings = [];
$newFlagsWritten = 0;
$alreadyFlaggedToday = 0;

/**
 * Save a security flag only if the same target
 * has not already been flagged today.
 */
function save_monitoring_flag(
    PDO $pdo,
    string $flagType,
    string $description,
    string $severity,
    ?int $userId = null,
    ?string $ipAddress = null,
    ?string $targetUsername = null
): bool {

    // Check duplicates using the available target identifier.
    if ($ipAddress !== null) {

        $check = $pdo->prepare("
            SELECT id
            FROM security_flags
            WHERE flag_type = ?
              AND ip_address = ?
              AND DATE(created_at) = CURDATE()
            LIMIT 1
        ");

        $check->execute([$flagType, $ipAddress]);

    } elseif ($userId !== null) {

        $check = $pdo->prepare("
            SELECT id
            FROM security_flags
            WHERE flag_type = ?
              AND user_id = ?
              AND DATE(created_at) = CURDATE()
            LIMIT 1
        ");

        $check->execute([$flagType, $userId]);

    } elseif ($targetUsername !== null) {

        $check = $pdo->prepare("
            SELECT id
            FROM security_flags
            WHERE flag_type = ?
              AND user_id IS NULL
              AND description LIKE ?
              AND DATE(created_at) = CURDATE()
            LIMIT 1
        ");

        $check->execute([
            $flagType,
            'Target username: ' . $targetUsername . ' |%'
        ]);

    } else {

        $check = $pdo->prepare("
            SELECT id
            FROM security_flags
            WHERE flag_type = ?
              AND user_id IS NULL
              AND ip_address IS NULL
              AND description = ?
              AND DATE(created_at) = CURDATE()
            LIMIT 1
        ");

        $check->execute([$flagType, $description]);
    }

    // Do not create a duplicate flag.
    if ($check->fetch()) {
        return false;
    }

    // Insert the new security flag.
    $insert = $pdo->prepare("
        INSERT INTO security_flags (
            user_id,
            ip_address,
            flag_type,
            description,
            severity,
            is_reviewed
        ) VALUES (?, ?, ?, ?, ?, 0)
    ");

    $insert->execute([
        $userId,
        $ipAddress,
        $flagType,
        $description,
        $severity
    ]);

    return true;
}


// ------------------------------------------------------
// PATTERN 1: IP ADDRESS OVER FAILURE THRESHOLD
// ------------------------------------------------------

$ipFailures = [];

foreach ($events as $event) {

    if (
        strtoupper($event['event_type']) !== 'LOGIN_FAILED' ||
        empty($event['ip_address'])
    ) {
        continue;
    }

    $ip = $event['ip_address'];
    $username = $event['username_typed'] ?? '';

    if (!isset($ipFailures[$ip])) {
        $ipFailures[$ip] = [
            'count' => 0,
            'usernames' => []
        ];
    }

    $ipFailures[$ip]['count']++;

    if ($username !== '') {
        $ipFailures[$ip]['usernames'][$username] = true;
    }
}

foreach ($ipFailures as $ip => $data) {

    $failureCount = $data['count'];

    if ($failureCount < $ipThreshold) {
        continue;
    }

    $usernameCount = count($data['usernames']);

    $description =
        "IP address {$ip} recorded {$failureCount} failed login attempts "
        . "across {$usernameCount} usernames in the last 24 hours. "
        . "Threshold: {$ipThreshold}.";

    $findings[] = [
        'pattern' => 'IP_OVER_THRESHOLD',
        'target' => $ip,
        'severity' => 'high',
        'details' => $description
    ];

    if (
        save_monitoring_flag(
            $pdo,
            'IP_OVER_THRESHOLD',
            $description,
            'high',
            null,
            $ip
        )
    ) {
        $newFlagsWritten++;
    } else {
        $alreadyFlaggedToday++;
    }
}

// ------------------------------------------------------
// PATTERN 2: ACCOUNT TARGETED FROM MULTIPLE IP ADDRESSES
// ------------------------------------------------------

$accountFailures = [];

foreach ($events as $event) {

    if (
        strtoupper($event['event_type']) !== 'LOGIN_FAILED' ||
        empty($event['username_typed']) ||
        empty($event['ip_address'])
    ) {
        continue;
    }

    $username = $event['username_typed'];
    $ip = $event['ip_address'];

    if (!isset($accountFailures[$username])) {
        $accountFailures[$username] = [
            'ips' => [],
            'count' => 0
        ];
    }

    $accountFailures[$username]['ips'][$ip] = true;
    $accountFailures[$username]['count']++;
}

foreach ($accountFailures as $username => $data) {

    $distinctIpCount = count($data['ips']);

    if ($distinctIpCount < 3) {
        continue;
    }

    $userStmt = $pdo->prepare("
        SELECT id
        FROM users
        WHERE username = ?
        LIMIT 1
    ");

    $userStmt->execute([$username]);

    $userRecord = $userStmt->fetch();

    $userId = $userRecord
        ? (int) $userRecord['id']
        : null;

    $ipList = implode(', ', array_keys($data['ips']));
    $failureCount = $data['count'];

    $description =
        "Target username: {$username} | "
        . "Received {$failureCount} failed login attempts from "
        . "{$distinctIpCount} different IP addresses in the last 24 hours. "
        . "IP addresses: {$ipList}.";

    $findings[] = [
        'pattern' => 'ACCOUNT_TARGETED',
        'target' => $username,
        'severity' => 'high',
        'details' => $description
    ];

    if (
        save_monitoring_flag(
            $pdo,
            'ACCOUNT_TARGETED',
            $description,
            'high',
            $userId,
            null,
            $userId === null ? $username : null
        )
    ) {
        $newFlagsWritten++;
    } else {
        $alreadyFlaggedToday++;
    }
}

// ------------------------------------------------------
// PATTERN 3: OTP GUESSING
// ------------------------------------------------------

$otpFailures = [];

foreach ($events as $event) {

    if (
        strtoupper($event['event_type']) !== 'OTP_FAILED' ||
        empty($event['user_id'])
    ) {
        continue;
    }

    $userId = (int) $event['user_id'];
    $eventTime = strtotime($event['created_at']);

    if (!isset($otpFailures[$userId])) {
        $otpFailures[$userId] = [];
    }

    $otpFailures[$userId][] = $eventTime;
}

foreach ($otpFailures as $userId => $failureTimes) {

    sort($failureTimes);

    $failureCount = count($failureTimes);
    $detected = false;

    // Check for 5 or more failures within any 10-minute window.
    for ($i = 0; $i < $failureCount; $i++) {

        $windowEnd = $failureTimes[$i] + 600;
        $countInWindow = 0;

        foreach ($failureTimes as $failureTime) {

            if (
                $failureTime >= $failureTimes[$i] &&
                $failureTime <= $windowEnd
            ) {
                $countInWindow++;
            }
        }

        if ($countInWindow >= 5) {
            $detected = true;
            break;
        }
    }

    if (!$detected) {
        continue;
    }

    $description =
        "Account ID {$userId} recorded at least 5 failed OTP attempts "
        . "within a 10-minute window.";

    $findings[] = [
        'pattern' => 'OTP_GUESSING',
        'target' => "User ID {$userId}",
        'severity' => 'critical',
        'details' => $description
    ];

    if (
        save_monitoring_flag(
            $pdo,
            'OTP_GUESSING',
            $description,
            'critical',
            (int) $userId
        )
    ) {
        $newFlagsWritten++;
    } else {
        $alreadyFlaggedToday++;
    }
}

// ------------------------------------------------------
// PATTERN 4: OFF-HOURS LOGIN
// ------------------------------------------------------

foreach ($events as $event) {

    if (
        strtoupper($event['event_type']) !== 'LOGIN_SUCCESS'
    ) {
        continue;
    }

    $loginTime = strtotime($event['created_at']);
    $hour = (int) date('G', $loginTime);

    // Detect successful logins from 12:00 AM to 4:59 AM.
    if ($hour < 5) {

        $username = $event['username_typed'] ?? 'Unknown';
        $userId = !empty($event['user_id'])
            ? (int) $event['user_id']
            : null;

        $description =
            "Target username: {$username} | "
            . "Off-hours login detected at "
            . date('Y-m-d H:i:s', $loginTime)
            . " Philippine time.";

        $findings[] = [
            'pattern' => 'OFF_HOURS_LOGIN',
            'target' => $username,
            'severity' => 'medium',
            'details' => $description
        ];

        if (
            save_monitoring_flag(
            $pdo,
            'OFF_HOURS_LOGIN',
            $description,
            'medium',
            $userId,
            null,
            $userId === null ? $username : null
        )
        ) {
            $newFlagsWritten++;
        } else {
            $alreadyFlaggedToday++;
        }
    }
}

// ------------------------------------------------------
// MONITORING SUMMARY REPORT
// ------------------------------------------------------

echo "\n";
echo "====================================================\n";
echo "       BAUG SECURITY MONITORING REPORT\n";
echo "====================================================\n";

echo "Scan timestamp: {$scanStartedAt} (Philippine Time)\n";
echo "Scan period: Last 24 hours\n";
echo "Events scanned: {$scannedEventCount}\n";

echo "----------------------------------------------------\n";
echo "DETECTED FINDINGS\n";
echo "----------------------------------------------------\n";

if (empty($findings)) {

    echo "No suspicious activity detected.\n";

} else {

    foreach ($findings as $index => $finding) {

        echo ($index + 1) . ". "
            . $finding['pattern'] . "\n";

        echo "   Target: "
            . $finding['target'] . "\n";

        echo "   Severity: "
            . strtoupper($finding['severity']) . "\n";

        echo "   Details: "
            . $finding['details'] . "\n\n";
    }
}

echo "----------------------------------------------------\n";
echo "FLAG SUMMARY\n";
echo "----------------------------------------------------\n";

echo "New security flags written: {$newFlagsWritten}\n";
echo "Already flagged today: {$alreadyFlaggedToday}\n";

echo "====================================================\n";
echo "Monitoring scan completed.\n";
echo "====================================================\n\n";