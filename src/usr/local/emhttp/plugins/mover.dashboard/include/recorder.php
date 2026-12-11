<?php
/* Mover Dashboard: records each mover run, for the Past runs list.
 *
 *   php recorder.php start|stop|save
 *
 * One small background process. It sleeps on inotifywait and wakes when the
 * mover's pid file or one of its file lists (/tmp/mover-files.*) appears or goes.
 * For each run it keeps counts and sizes only, never file names: when it started
 * and ended, what started it, how many files left the pool and how many stayed,
 * how much each disk gained (its used space, as df shows it), and how many mover
 * lines in the syslog reported an error.
 *
 * The list is kept in RAM (/var/run/mover.dashboard/runs.json) and copied to the
 * flash drive at most once an hour, and when the array stops (event/stopping).
 */

const STATE_DIR = '/var/run/mover.dashboard';
const RUNS_RAM = STATE_DIR.'/runs.json';
const RUNS_FLASH = '/boot/config/plugins/mover.dashboard/runs.json';
const PID_FILE = STATE_DIR.'/recorder.pid';
// Held by the running recorder for its whole life, so a second one cannot start.
const LOCK_FILE = STATE_DIR.'/recorder.lock';
const MOVER_PID = '/var/run/mover.pid';
const KEEP_RUNS = 30;
const FLASH_EVERY = 3600;
// A disk's used space settles a few seconds after the last write.
const SETTLE = 5;
// A list longer than this is not counted: its names would take too much memory.
const MAX_LIST = 200000;

function read_json($file) {
  $raw = @file_get_contents($file);
  $data = $raw === false ? null : json_decode($raw, true);
  return is_array($data) ? $data : null;
}

function write_json($file, $data) {
  $tmp = $file.'.'.getmypid();
  if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES)) === false) return false;
  return @rename($tmp, $file);
}

function recorder_pid() {
  $pid = trim((string)@file_get_contents(PID_FILE));
  if (!ctype_digit($pid) || !is_dir("/proc/$pid")) return 0;
  return str_contains((string)@file_get_contents("/proc/$pid/cmdline"), 'recorder.php') ? (int)$pid : 0;
}

// The runs on the flash drive go to RAM, unless RAM already has newer ones (a
// plugin update restarts the recorder, but RAM survives it).
function load_runs() {
  @mkdir(STATE_DIR, 0700, true);
  $runs = read_json(RUNS_RAM);
  if ($runs === null) {
    $runs = read_json(RUNS_FLASH) ?? [];
    write_json(RUNS_RAM, $runs);
  }
  return $runs;
}

function save_to_flash() {
  $ram = @file_get_contents(RUNS_RAM);
  $flash = @file_get_contents(RUNS_FLASH);
  if ($ram === false || $ram === $flash || ($flash === false && $ram === '[]')) return false;
  @mkdir(dirname(RUNS_FLASH), 0700, true);
  $tmp = RUNS_FLASH.'.'.getmypid();
  if (@file_put_contents($tmp, $ram) === false) return false;
  return @rename($tmp, RUNS_FLASH);
}

function mover_pid() {
  $pid = trim((string)@file_get_contents(MOVER_PID));
  if (!ctype_digit($pid) || !is_dir("/proc/$pid")) return 0;
  return str_contains((string)@file_get_contents("/proc/$pid/cmdline"), 'mover') ? (int)$pid : 0;
}

function cmdline($pid) {
  return trim(str_replace("\0", ' ', (string)@file_get_contents("/proc/$pid/cmdline")));
}

// What started the run, from the processes above the mover: cron, the Move
// button (emhttpd, or PHP for a plugin's button), a shell, or Mover Tuning's
// cache watchdog. Mover Tuning also names it in MOVER_RUN_METHOD.
function trigger_of($pid) {
  $env = (string)@file_get_contents("/proc/$pid/environ");
  $method = preg_match('/(?:^|\0)MOVER_RUN_METHOD=([^\0]*)/', $env, $m) ? $m[1] : '';
  $comms = [];
  for ($p = $pid, $i = 0; $p > 1 && $i < 12; $i++) {
    if (str_contains(cmdline($p), 'watchdog')) return 'Cache watchdog';
    $comms[] = trim((string)@file_get_contents("/proc/$p/comm"));
    $status = (string)@file_get_contents("/proc/$p/status");
    $p = preg_match('/^PPid:\s+(\d+)/m', $status, $m) ? (int)$m[1] : 0;
  }
  if ($method === 'cron' || in_array('crond', $comms, true)) return 'Schedule';
  if ($method === 'web button') return 'Move button';
  foreach ($comms as $c) {
    if ($c === 'emhttpd' || str_starts_with($c, 'php')) return 'Move button';
    if ($c === 'ttyd' || str_starts_with($c, 'sshd')) return 'Command line';
  }
  return $method === 'cli' ? 'Command line' : null;
}

// Used bytes of each mounted array disk and pool, from the mount's counters (df).
function used_space() {
  $names = [];
  foreach (@parse_ini_file('/var/local/emhttp/disks.ini', true) ?: [] as $d) {
    if (in_array($d['type'] ?? '', ['Data', 'Cache'], true)) $names[$d['name']] = true;
  }
  $used = [];
  foreach (file('/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $mnt = explode(' ', $line)[1] ?? '';
    if (!preg_match('#^/mnt/([^/]+)$#', $mnt, $m) || !isset($names[$m[1]])) continue;
    $total = @disk_total_space($mnt);
    $free = @disk_free_space($mnt);
    if ($total !== false && $free !== false) $used[$m[1]] = $total - $free;
  }
  return $used;
}

function syslog_size() {
  clearstatcache(true, '/var/log/syslog');
  return (int)@filesize('/var/log/syslog');
}

// The mover's lines in the syslog from the run's start: errors, whether it
// finished, and whether emhttpd started it (the Move button: emhttpd starts the
// mover in the background, so it is no longer among the mover's parents).
function syslog_since($offset, $start) {
  $out = ['errors' => 0, 'finished' => false, 'emhttpd' => false];
  $size = syslog_size();
  if ($size < $offset) $offset = 0; // rotated
  $fh = @fopen('/var/log/syslog', 'r');
  if (!$fh) return $out;
  fseek($fh, max($offset, $size - 4194304));
  while (($line = fgets($fh)) !== false) {
    $t = strtotime(substr($line, 0, 15));
    if ($t && $t > time() + 86400) $t = strtotime('-1 year', $t);
    if (!$t || $t < $start - 2) continue;
    if (str_contains($line, 'emhttpd: shcmd') && str_contains($line, '/mover')) $out['emhttpd'] = true;
    if (!preg_match('/ move: (.*)$/', $line, $m)) continue;
    if ($m[1] === 'mover: finished' || str_starts_with($m[1], 'Mover tuning plugin done')) $out['finished'] = true;
    elseif (preg_match('/\berror\b|\bfailed\b|no space left/i', $m[1])) $out['errors']++;
  }
  fclose($fh);
  return $out;
}

class Recorder {
  public $runs;
  private $run = null;     // the run in progress
  private $lists = [];     // file list => [mtime, size, names of the files on it]
  private $ended = 0;      // when the run's pid file went; it is closed SETTLE s later
  private $lastFlash;

  function __construct() {
    $this->runs = load_runs();
    $this->lastFlash = (int)@filemtime(RUNS_FLASH);
  }

  // Called on every wake-up: an inotify event, or the timeout.
  function check() {
    $pid = mover_pid();
    if ($pid && (!$this->run || $this->run['pid'] !== $pid)) {
      if ($this->run) $this->close();
      $this->begin($pid);
    }
    if ($this->run) {
      $this->read_lists();
      if (!$pid && !$this->ended) $this->ended = time();
      if ($this->ended && time() - $this->ended >= SETTLE) $this->close();
    }
    if (time() - $this->lastFlash >= FLASH_EVERY && save_to_flash()) $this->lastFlash = time();
  }

  // Seconds until check() has something to do without an event.
  function timeout() {
    if ($this->ended) return max(1, SETTLE - (time() - $this->ended));
    return $this->run ? 10 : 60;
  }

  private function begin($pid) {
    $cmd = cmdline($pid);
    $this->run = [
      'pid' => $pid,
      'start' => (int)@filemtime(MOVER_PID) ?: time(),
      'tool' => preg_match('/ca\.mover\.tuning|age_mover/', $cmd) ? 'Mover Tuning' : 'Unraid',
      'trigger' => trigger_of($pid),
      'used' => used_space(),
      // a little before now, for the line that started it
      'syslog' => max(0, syslog_size() - 8192),
      'listed' => 0, 'moved' => 0, 'stayed' => 0, 'counted' => true,
    ];
    $this->lists = [];
    $this->ended = 0;
  }

  // Each list the mover writes for a share is read once it is complete. When it
  // goes, the share is done: a file still on the pool stayed (in use, or already
  // on the array), any other was moved. A file already gone on the first read
  // was moved before the read.
  private function read_lists() {
    clearstatcache();
    $seen = [];
    foreach (glob('/tmp/mover-files.*') ?: [] as $list) {
      $seen[$list] = true;
      $mtime = @filemtime($list);
      $size = @filesize($list);
      if (!$size || (isset($this->lists[$list]) && $this->lists[$list][0] === $mtime && $this->lists[$list][1] === $size)) continue;
      $files = [];
      $fh = @fopen($list, 'r');
      for ($n = 0; $fh && ($path = fgets($fh)) !== false; $n++) {
        if ($n >= MAX_LIST) { $files = null; $this->run['counted'] = false; break; }
        $path = rtrim($path, "\n");
        if (!is_dir($path)) $files[] = $path;
      }
      if ($fh) fclose($fh);
      $this->lists[$list] = [$mtime, $size, $files];
    }
    foreach ($this->lists as $list => [, , $files]) {
      if (isset($seen[$list])) continue;
      foreach ($files ?? [] as $path) {
        $this->run['listed']++;
        if (file_exists($path)) $this->run['stayed']++;
        else $this->run['moved']++;
      }
      unset($this->lists[$list]);
    }
  }

  private function close() {
    $r = $this->run;
    // A list still there when the mover was stopped counts as it stands.
    foreach ($this->lists as [, , $files]) {
      foreach ($files ?? [] as $path) {
        $r['listed']++;
        if (file_exists($path)) $r['stayed']++;
        else $r['moved']++;
      }
    }
    $before = $r['used'];
    $after = used_space();
    $added = [];
    foreach ($after as $disk => $bytes) {
      $delta = $bytes - ($before[$disk] ?? $bytes);
      if ($delta >= 1048576) $added[$disk] = $delta;
    }
    $log = syslog_since($r['syslog'], $r['start']);
    $trigger = $log['emhttpd'] ? 'Move button' : $r['trigger'];
    $this->runs[] = [
      'start' => $r['start'],
      'end' => $this->ended ?: time(),
      'tool' => $r['tool'],
      'trigger' => $trigger,
      'files' => $r['counted'] && $r['listed'] ? ['moved' => $r['moved'], 'stayed' => $r['stayed']] : null,
      'added' => $added,
      'errors' => $log['errors'],
      'finished' => $log['finished'],
    ];
    $this->runs = array_slice($this->runs, -KEEP_RUNS);
    write_json(RUNS_RAM, $this->runs);
    $this->run = null;
    $this->lists = [];
    $this->ended = 0;
  }
}

function daemon() {
  @mkdir(STATE_DIR, 0700, true);
  // 'e': inotifywait must not inherit the lock, or it could outlive us holding it.
  $lock = @fopen(LOCK_FILE, 'ce');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
  file_put_contents(PID_FILE, getmypid());
  $rec = new Recorder();
  $watch = null;
  $out = null;
  if (is_executable('/usr/bin/inotifywait')) {
    // setpriv: inotifywait ends with us, also when we are killed.
    $pre = is_executable('/usr/bin/setpriv') ? ['/usr/bin/setpriv', '--pdeathsig', 'TERM'] : [];
    $watch = proc_open([...$pre, '/usr/bin/inotifywait', '-m', '-q', '-e', 'create,close_write,delete', '--format', '%w%f',
      '--include', '^(/var/run/mover\\.pid|/tmp/mover-files\\..*)$', '/var/run/', '/tmp/'],
      [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $out = $watch ? $pipes[1] : null;
  }
  $quit = false;
  pcntl_async_signals(true);
  foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) pcntl_signal($sig, function () use (&$quit) { $quit = true; });
  $rec->check();
  while (!$quit) {
    if ($out) {
      $r = [$out]; $w = $e = null;
      if (@stream_select($r, $w, $e, $rec->timeout()) > 0 && fgets($out) === false) {
        proc_close($watch);
        $watch = $out = null;
      }
    } else {
      // Without inotifywait, look every 2 s: a run shorter than that may be missed.
      sleep(2);
    }
    $rec->check();
  }
  if ($watch) {
    proc_terminate($watch);
    proc_close($watch);
  }
  @unlink(PID_FILE);
}

switch ($argv[1] ?? '') {
  case 'daemon':
    daemon();
    break;
  case 'start':
    if (!recorder_pid()) exec('nohup setsid php '.escapeshellarg(__FILE__).' daemon >/dev/null 2>&1 &');
    break;
  case 'stop':
    if ($pid = recorder_pid()) {
      posix_kill($pid, SIGTERM);
      for ($i = 0; $i < 50 && is_dir("/proc/$pid"); $i++) usleep(100000);
    }
    break;
  case 'save':
    save_to_flash();
    break;
  default:
    fwrite(STDERR, "usage: recorder.php start|stop|save\n");
    exit(1);
}
