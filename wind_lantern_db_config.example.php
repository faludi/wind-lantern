<?php
return [
    'dsn' => 'mysql:host=mysql.example.com;dbname=wind_lantern;charset=utf8mb4',
    'username' => 'database_username',
    'password' => 'database_password',
    // Generate with: php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
    'enrollment_secret' => 'replace_with_64_random_hex_characters',
];