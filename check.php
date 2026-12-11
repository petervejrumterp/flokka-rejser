<?php
// Åbn /check.php for at se, om serveren er sat rigtigt op. Slet filen igen, når det virker.
header('Content-Type: text/plain; charset=utf-8');
$CFG = require is_file(__DIR__.'/config.php') ? __DIR__.'/config.php' : __DIR__.'/config.sample.php';
$ok = fn($b) => $b ? 'OK     ' : 'MANGLER';
echo "PHP ".PHP_VERSION."\n";
echo $ok(version_compare(PHP_VERSION,'8.0','>=')), " PHP 8.0 eller nyere\n";
echo $ok(extension_loaded('pdo_sqlite')), " pdo_sqlite (databasen)\n";
echo $ok(extension_loaded('gd')), " gd (billeder)\n";
echo $ok(extension_loaded('mbstring')), " mbstring (anbefalet)\n";
$d = $CFG['data_dir'];
if (!is_dir($d)) @mkdir($d, 0775, true);
echo $ok(is_dir($d) && is_writable($d)), " data-mappen kan skrives: $d\n";
if (extension_loaded('pdo_sqlite') && is_dir($d)) {
  try { new PDO('sqlite:'.$d.'/test.sqlite'); @unlink($d.'/test.sqlite'); echo "OK      kan oprette SQLite-database\n"; }
  catch (Throwable $e) { echo "MANGLER kan ikke oprette database: ".$e->getMessage()."\n"; }
}
echo "\nphp.ini: ".(php_ini_loaded_file() ?: 'ingen fundet (kør: php --ini)')."\n";
