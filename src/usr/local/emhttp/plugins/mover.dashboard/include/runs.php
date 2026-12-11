<?php
/* Mover Dashboard: the recorded mover runs (include/recorder.php), newest first. */
header('Content-Type: application/json');
header('Cache-Control: no-store');

$runs = json_decode((string)@file_get_contents('/var/run/mover.dashboard/runs.json'), true);
$pid = trim((string)@file_get_contents('/var/run/mover.dashboard/recorder.pid'));
echo json_encode([
  'recording' => ctype_digit($pid) && str_contains((string)@file_get_contents("/proc/$pid/cmdline"), 'recorder.php'),
  'runs' => is_array($runs) ? array_reverse($runs) : [],
], JSON_UNESCAPED_SLASHES);
