<?php
// Prints type, id and stored color of every customer, project and activity (dev/ci.sh compares states).
// env: DATABASE_URL
$url = parse_url(getenv('DATABASE_URL'));
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $url['host'], $url['port'] ?? 3306, ltrim($url['path'], '/'));
$pdo = new PDO($dsn, urldecode($url['user']), urldecode($url['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

foreach (['customers', 'projects', 'activities'] as $table) {
    foreach ($pdo->query("SELECT id, color FROM kimai2_$table ORDER BY id") as $row) {
        echo $table, ' ', $row['id'], ' ', $row['color'] ?? '-', "\n";
    }
}
