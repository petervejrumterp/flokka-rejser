<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
$u = current_user();
$id = (string)($_GET['id'] ?? '');
if (!$u || !preg_match('/^[a-f0-9]{16,40}$/', $id)) { http_response_code(404); exit; }
$q = pdo()->prepare('SELECT owner FROM assets WHERE id=?'); $q->execute([$id]);
$owner = $q->fetchColumn();
// Kun ejeren og Plus-medlemmer (og moderatorer) må se billeder.
if ($owner === false || ($owner !== $u['id'] && !has_plus($u))) { http_response_code(404); exit; }
$file = cfg('data_dir') . '/uploads/' . $id . '.jpg';
if (!is_file($file)) { http_response_code(404); exit; }
header('Content-Type: image/jpeg');
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($file));
readfile($file);
