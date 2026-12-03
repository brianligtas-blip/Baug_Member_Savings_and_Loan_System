<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../vendor/autoload.php';


// Load private configuration outside htdocs.
$privateConfigPath = dirname(__DIR__, 3)
    . DIRECTORY_SEPARATOR
    . 'baug_private'
    . DIRECTORY_SEPARATOR
    . 'config.php';

if (!is_file($privateConfigPath)) {
    error_log('BAUG private configuration file not found.');
    $mailConfig = [];
} else {
    $privateConfig = require $privateConfigPath;
    $mailConfig = $privateConfig['mail'] ?? [];
}


function send_email($recipient, $recipientName, $subject, $message)
{
        global $mailConfig;

        $requiredConfig = [
            'host',
            'username',
            'password',
            'port',
            'from_email',
            'from_name'
        ];

        foreach ($requiredConfig as $key) {
            if (empty($mailConfig[$key])) {
                error_log('BAUG mail configuration is incomplete.');
                return false;
            }
        }

        $mail = new PHPMailer(true);

    try {
        // Gmail SMTP settings
        $mail->isSMTP();
        $mail->Host       = $mailConfig['host'];
        $mail->SMTPAuth   = true;
        $mail->Username   = $mailConfig['username'];
        $mail->Password   = $mailConfig['password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $mailConfig['port'];

        // Sender information
        $mail->setFrom(
            $mailConfig['from_email'],
            $mailConfig['from_name']
        );

        // Recipient information
        $mail->addAddress($recipient, $recipientName);

        // Email content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        $mail->send();

        return true;

    } catch (Exception $e) {

        error_log("Email sending failed: " . $mail->ErrorInfo);

        return false;
    }
}