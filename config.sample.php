<?php

return [
    'database' => [
        'host' => 'localhost',
        'dbname' => 'baug_member_system',
        'username' => 'your_database_username',
        'password' => 'your_database_password',
    ],

    'mail' => [
        'host' => 'smtp.example.com',
        'username' => 'your_email@example.com',
        'password' => 'your_email_app_password',
        'port' => 587,
        'from_email' => 'your_email@example.com',
        'from_name' => 'Baug Savings and Loan System',
    ],

    'recaptcha' => [
        'site_key' => 'YOUR_RECAPTCHA_SITE_KEY',
        'secret_key' => 'YOUR_RECAPTCHA_SECRET_KEY',
    ],
];