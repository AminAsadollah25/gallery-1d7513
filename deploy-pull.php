<?php
// Reserve-deploy voor verkoop.expertgroepnederland.nl.
// Draait als ingeroosterde taak in Plesk ("Een PHP-script uitvoeren", elke 5 minuten).
// Haalt de branch 'verkoop-live' van GitHub op en zet gewijzigde bestanden in de website-map.
// Komt FTP al door, dan zijn de bestanden gelijk en doet dit niets.
// Nodig in badkamer-config.php: 'github_token' => 'github_pat_...' (fine-grained, alleen Contents: read voor deze repo).
// Uitvoer alleen bij een wijziging (stdout) of een fout (stderr, exit 1: Plesk mailt dan).

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const REPO = 'aminasadollah25/gallery-1d7513';
const BRANCH = 'verkoop-live';
const BESTANDEN = ['index.html', 'logo.svg', '.htaccess', 'api.php', 'data/.htaccess', 'deploy-pull.php'];

function fout(string $m): void { fwrite(STDERR, 'deploy-pull: ' . $m . "\n"); exit(1); }

function laadConfig(): array {
  foreach ([dirname(__DIR__) . '/badkamer-config.php', __DIR__ . '/config.php'] as $f) {
    if (is_file($f)) { $c = require $f; if (is_array($c)) return $c; }
  }
  return [];
}
$CFG = laadConfig();
$token = trim((string)($CFG['github_token'] ?? ''));
if ($token === '') fout("geen 'github_token' in badkamer-config.php.");
$dataDir = (string)($CFG['data_dir'] ?? (__DIR__ . '/data'));

function haal(string $url, string $accept, string $token): string {
  $headers = ['Accept: ' . $accept, 'Authorization: Bearer ' . $token, 'User-Agent: verkoop-deploy-pull', 'X-GitHub-Api-Version: 2022-11-28'];
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) fout("geen verbinding met GitHub ($err).");
  } else {
    $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'timeout' => 60, 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
    if ($body === false) fout('geen verbinding met GitHub.');
  }
  if ($code === 401 || $code === 403) fout("GitHub weigert het token ($code). Is het verlopen? Maak een nieuw token en zet het in badkamer-config.php.");
  if ($code !== 200) fout("GitHub gaf $code voor $url.");
  return (string)$body;
}

$api = 'https://api.github.com/repos/' . REPO;
$sha = trim(haal("$api/commits/" . BRANCH, 'application/vnd.github.sha', $token));
if (!preg_match('/^[0-9a-f]{40}$/', $sha)) fout('onverwacht antwoord van GitHub voor de branch.');

if (!is_dir($dataDir)) @mkdir($dataDir, 0700, true);
$shaFile = rtrim($dataDir, '/') . '/live-sha.txt';
if (is_file($shaFile) && trim((string)file_get_contents($shaFile)) === $sha) exit(0);

// Eerst alles ophalen en controleren, pas daarna schrijven (geen halve website)
$nieuw = [];
foreach (BESTANDEN as $pad) $nieuw[$pad] = haal("$api/contents/$pad?ref=$sha", 'application/vnd.github.raw', $token);
if (stripos($nieuw['index.html'], '<html') === false) fout('index.html van GitHub ziet er niet goed uit; niets gewijzigd.');
foreach (['api.php', 'deploy-pull.php'] as $p) if (strpos($nieuw[$p], '<?php') !== 0) fout("$p van GitHub ziet er niet goed uit; niets gewijzigd.");

$gewijzigd = [];
foreach ($nieuw as $pad => $inhoud) {
  $doel = __DIR__ . '/' . $pad;
  if (is_file($doel) && hash_file('sha256', $doel) === hash('sha256', $inhoud)) continue;
  if (!is_dir(dirname($doel))) @mkdir(dirname($doel), 0755, true);
  $tmp = $doel . '.new';
  if (file_put_contents($tmp, $inhoud) === false || !rename($tmp, $doel)) fout("kon $pad niet schrijven.");
  $gewijzigd[] = $pad;
}
file_put_contents($shaFile, $sha . "\n");
if ($gewijzigd) echo 'Bijgewerkt naar ' . substr($sha, 0, 7) . ': ' . implode(', ', $gewijzigd) . "\n";
