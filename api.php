<?php
// Kleine server tussen het verkoopformulier en Airtable (PHP-versie voor gewone webhosting, zoals mijndomein).
// Doet precies hetzelfde als netlify/functions/api.mjs.
// De Airtable-sleutel staat alleen in config.php op de server, nooit in de browser.
// Alleen de acties hieronder zijn toegestaan; andere tabellen (zoals Sync instellingen) zijn niet bereikbaar.
// Iedereen logt in met een persoonlijke code uit "Badkamer verkopers". Verkopers zien alleen hun eigen orders;
// beheerders zien alles en beheren de verkopers. access_code (config.php) is de noodcode voor beheer.

declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('serialize_precision', '-1');

// ---------- instellingen ----------
function laadConfig(): array {
  foreach ([dirname(__DIR__) . '/badkamer-config.php', __DIR__ . '/config.php'] as $f) {
    if (is_file($f)) { $c = require $f; if (is_array($c)) return $c; }
  }
  return [];
}
$CFG = laadConfig();
define('TOKEN', (string)($CFG['airtable_token'] ?? getenv('AIRTABLE_TOKEN') ?: ''));
define('ACCESS_CODE', (string)($CFG['access_code'] ?? getenv('ACCESS_CODE') ?: ''));
define('BASE', (string)($CFG['airtable_base'] ?? 'apprg09P0WXuq0rzl'));
define('API_URL', rtrim((string)($CFG['api_url'] ?? 'https://api.airtable.com/v0'), '/'));
define('CONTENT_URL', rtrim((string)($CFG['content_url'] ?? 'https://content.airtable.com/v0'), '/'));
define('DATA_DIR', (string)($CFG['data_dir'] ?? (__DIR__ . '/data')));

const T = [
  'rel' => 'tblxZx3pO1pt37SZG', // Relaties
  'art' => 'tblflzdxZAO4aCgVu', // Artikelen
  'pak' => 'tblHEO5vWtnSA4kVr', // Badkamer pakketten
  'upg' => 'tblElNRfyMPz3KzmX', // Badkamer upgrades
  'ord' => 'tbl0vRCH72NdNOW2M', // Badkamer orders
  'reg' => 'tblaFJnyCVwAJx4UT', // Badkamer orderregels
  'lev' => 'tblWnJXRB591VAfD1', // Badkamer leveranciers
  'ond' => 'tblCICnqPvxnwgIMp', // Badkamer onderdelen
  'vk'  => 'tblnRzUX5noE9m9tI', // Badkamer verkopers
];
const VK = ['pin' => 'fldARAfnb2znxUPll', 'pinNodig' => 'fld0FbGqHdULl25J1', 'totp' => 'fldmsWgatOTYF6qbZ', 'totpActief' => 'fldzP3GcWbJ5fSVkW', 'naam' => 'fld6VmxLgstYALSw8', 'code' => 'fldLhe0vT5aprB2wa', 'rol' => 'fldQ7HNWhZAdXdYvb', 'actief' => 'fldDUXrwsAlKyAtyQ', 'email' => 'fldTQS1d1uJhh7f9q', 'tel' => 'fldl1SX4CC5Dr1wO0', 'login' => 'fldxTp7YHGFNuvtaX', 'codeDatum' => 'fld1G8plSczHUdaPS', 'opslag' => 'fldan2J4zfwdbTHwW'];
// Prijsopslag van de verkoper (bijv. 10 = alle prijzen die hij ziet 10% hoger, voor zijn commissie), vastgelegd op de order
const ORD_OPSLAG = 'fldsobgilMgmYtf4k';
function opslagVan($v): int { $n = (int)round(is_numeric($v) ? (float)$v : 0); return $n > 0 && $n <= 50 ? $n : 0; }
// Goedkeuring bij een marge onder MIN_MARGE
const GK = ['status' => 'fldPh2hoNWj25e4CZ', 'marge' => 'fldZw5cPoH0mAxyoR', 'door' => 'fldd1qrripmYD4ipI', 'op' => 'fldXG6abccDsMUKD2', 'reactie' => 'fldYfSwgxFjcZtXUt', 'reden' => 'fld54kzLI9JV676mZ', 'versie' => 'fldQjO0P3e7TyOtSb'];
const MARGE_VELD = 'fldNzctp3jsuKfwdJ';
const MIN_MARGE = 0.35;
const KORTING_VELD = 'fldE4mhMCb9lhqYY2';
const O = ['verkoper' => 'fld6xoOuZha6Yexij', 'verkoperId' => 'fldPd1GRu4Kd2vjQS', 'status' => 'fldhkfLpjUt04onwS', 'exactId' => 'fld39NWuhp7DKmrus'];
// Velden voor het beheer-dashboard (geen handtekening of formulierdata: die zijn groot)
// Alle beslissingen over goedkeuring; alleen de server schrijft dit veld
const GK_HIST = 'fldBwh2x4hmbtlEWl';
// Tijdelijke waarneming: een beheerder geeft een order aan een andere verkoper; de eigen verkoper blijft eigenaar
const WN = ['id' => 'fldDlDwkBMINCymJp', 'naam' => 'fldmDLWPPtot8KfKI', 'tot' => 'fldTU4D0JWh6Ha5Px'];
function vandaag(): string { return (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d'); }
function waarneemt(array $u, ?array $f): bool {
  return !empty($u['id']) && ($f[WN['id']] ?? null) === $u['id'] && (empty($f[WN['tot']]) || $f[WN['tot']] >= vandaag());
}
// Een goedkeuring geldt alleen voor die prijs en inhoud; het formulier zet ze als 'inhoud' in de order-JSON
const JSON_VELD = 'fldeYw0PvEml1JcJt';
function gkVersie($f) {
  $j = json_decode((string) ($f[JSON_VELD] ?? ''), true);
  return is_array($j) && is_string($j['inhoud'] ?? null) ? $j['inhoud'] : '';
}
function histRegel($oud, string $wat, $marge, $opm): string {
  $d = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('d-m-Y H:i');
  $regel = implode(' | ', array_filter([$d, $wat, is_int($marge) || is_float($marge) ? 'marge ' . number_format($marge * 100, 1, ',', '') . '%' : '', trim((string)preg_replace('/\s+/u', ' ', (string)($opm ?? '')))], fn($x) => $x !== ''));
  return mb_substr(implode("\n", array_filter([(string)($oud ?? ''), $regel], fn($x) => $x !== '')), -5000);
}
// Annuleren door het beheer: de order blijft bestaan, maar niemand kan hem meer bewerken of versturen
const ANN = ['info' => 'fldaDZos27BFm5zAY', 'vorige' => 'fldyQJr2Vt5Skk0SF'];
function nietGeannuleerd(array $r): void {
  if (($r['fields']['fldhkfLpjUt04onwS'] ?? null) === 'Geannuleerd') throw new Fail(409, 'bad_request', 'Deze order is geannuleerd.');
}
const ORD_ADMIN = [ANN['info'], 'fldJwcYL3itv3lt8I', 'fld4YG1SQMDZ0z1zq', 'fldfkGmRYq5fq8zBm', WN['id'], WN['naam'], WN['tot'], GK_HIST, 'fldPh2hoNWj25e4CZ', 'fldZw5cPoH0mAxyoR', 'fldd1qrripmYD4ipI', 'fldXG6abccDsMUKD2', 'fldYfSwgxFjcZtXUt', 'fld54kzLI9JV676mZ', 'fldr72EvSG7cQGvJi', 'fldZml0moCee9wDm4', 'fldrI2vyYjR0uCEJw', 'fldhkfLpjUt04onwS', 'fldYdNEpk7qan0wif', 'fldAI9KgGanil4f17', 'fld6xoOuZha6Yexij', 'fldPd1GRu4Kd2vjQS', 'fldNzctp3jsuKfwdJ', 'fldljWPPlsWoqx5Ks', 'fldKWzFZQJnjofO6z', 'fldXZMwv3gWFbZUmv', 'fld5HHPPO2QaKZMUn', 'flda28DE4BREpa9wj', 'fldJGMRSo3a1AXQHm', 'fld3DgCfcj4TUOwyw', 'fldZjfxnENfLIJpzG', 'fldFIVEt6LnU38Rrm', 'fldPv2MVjO8CGYNAx'];
const REL_FIELDS = ['fldcuASIPQCUQei30', 'fldhPuYjCpknPiYF5', 'fldT8we6MEL43xbWY', 'fldC0989e2hSnyG0q', 'fldBbEI9mqzDExPbZ', 'fld0V1vNSde0OdAxr', 'fldsWFkhGBxRSpofv'];
const ART_FIELDS = ['fldrHdHMKvcA6PX4I', 'fldonc2CQ6CNu6UHI', 'fldf6c1D4Ebqx4zdY', 'fld66bhS7SRJYI39U', 'fld2sKAFzfXXjvQZw', 'fldn9o5SSIjqjCQod', 'fldwGNsfp08cwG49X', 'fldNnCssSRAIMsf2s',
  'fldNms45idhAUF0Io', 'fld5fXIftmkG98ewX', 'fldQjiD72IDUhxHO6', 'fldhTaQuBGOBGlgb5', 'fldO0wZTFrXeiw5ua']; // + zoekcode, extra omschrijving, verkoop-opmerkingen, barcode
const PAK_FIELDS = ['fldnG4eQgqAsOJagG', 'fldetoKVHYvjNznUh', 'fldHlGFEo1nqxCtEe', 'fldnXAJnpqT1O64uW', 'fldKI0TAQwQv4v6tK', 'fld9XRHFtLPfh1m3Z', 'fldjykmKI8oa8Npq6', 'fldKNIzZpisWllX38', 'fldDQa6SKW3D2F50k', 'fldS6b5ve0WtMXNEs', 'fld8NnCzMGqktU1jF'];
const UPG_FIELDS = ['fldRaFahswCddshXf', 'fldAAC4Ezm2nJ0l63', 'fldcq0UCLYpTog1fr', 'fldmupd1lBOG6Qsej', 'fldFDFgr1hAjBCFuj', 'fldUiwjN9eW7eJTTP', 'fldbaFO0qFczWU9Vl', 'fldFyCNPwExbJG5qy', 'fldIsPzOIRrO5sBoC', 'fld8VP4m7rrSVVx7B'];
// Velden die het formulier in Badkamer orders mag schrijven
const ORD_WRITE = ['fld58xv4BZ5lPeouo', 'fldB9O0Qxsr2gVHqX', 'fldrgrJHxWSmosXbp', 'fldiDBi7XYLCRW67e', 'fldZzg4VXEmebQ5Ds', 'fldhXK1WwQLKTOuYl', 'fldrPAOHI5yTrlGhH', 'fldZml0moCee9wDm4', 'fldhkfLpjUt04onwS', 'fld6xoOuZha6Yexij', 'fldAI9KgGanil4f17', 'fldzdF2SMp78jWJCC', 'fldrI2vyYjR0uCEJw', 'fldVaakhfS7FR5nIg', 'fld4av3cWJCzsBFup', 'fldZjfxnENfLIJpzG', 'fldtjawfpDu2cE54a', 'fldZYZ4FTwjynF6Lh', 'fldvEDw2nDPaMpVWj', 'fldycdxAzfuHVm9pu', 'fldU9SPTvaZpm8JfL', 'fldDszrRvki1F99dt', 'fldUzk8Gz0wdOWuvW', 'fldTYBXzLGSzeYTgk', 'fldnash9dvP6cCBxv', 'fldPv2MVjO8CGYNAx', 'fldl0LEfTekP5Xomq', 'fldrshouPbhAoWGvS', 'fldKWzFZQJnjofO6z', 'fldJ3VQsBPSW6ME8f', 'fldX313TIfcL8H5KP', 'fldE4mhMCb9lhqYY2', 'fldYdNEpk7qan0wif', 'fldEexHOijIkBVBK1', 'fldSUEJeMM83KFVNc', 'fldJwcYL3itv3lt8I', 'fldzXsLlw4hq5IfQf', 'fldPA13g3eKW09xA7', 'fld37fz81UfoWYsb8', 'fldLXVVNPpDnLghZO', 'fldXZMwv3gWFbZUmv', 'fldxWZWqgOxRXLNU5', 'fldYLjfuFZ73YOo1n', 'fldeYw0PvEml1JcJt', 'fldNzctp3jsuKfwdJ', 'fldljWPPlsWoqx5Ks', 'fld54kzLI9JV676mZ'];
const ORD_READ = [ANN['info'], WN['id'], WN['naam'], WN['tot'], 'fldQjO0P3e7TyOtSb', 'fldPh2hoNWj25e4CZ', 'fldZw5cPoH0mAxyoR', 'fldd1qrripmYD4ipI', 'fldYfSwgxFjcZtXUt', 'fld54kzLI9JV676mZ', 'fldr72EvSG7cQGvJi', 'fldPd1GRu4Kd2vjQS', 'fld5HHPPO2QaKZMUn', 'flda28DE4BREpa9wj', 'fldJGMRSo3a1AXQHm', 'fld3DgCfcj4TUOwyw', 'fldlDVzaCDy9mCtQH', 'fldrI2vyYjR0uCEJw', 'fldhkfLpjUt04onwS', 'fldYdNEpk7qan0wif', 'fldAI9KgGanil4f17', 'fldXZMwv3gWFbZUmv', 'fld6xoOuZha6Yexij', 'fldeYw0PvEml1JcJt', 'fldYLjfuFZ73YOo1n', 'fld5t6II9cqH4Erpe', 'fldZjfxnENfLIJpzG'];
const REG_WRITE = ['fldIFUxv4vB0WHb63', 'fldjtj1MRoqJDl32e', 'fldfkqPrjBLHn8bve', 'fldmLe18tpTrsBqjU', 'fldZuTFQlv4OGlK4b', 'fldociuEcgRvHyERC', 'fldee4jj5m3NEdXB7', 'fldU7D2ngw3UhFLrt', 'fldVO5mxqJrAjGdyv', 'fld52sdBnQBkbkbov', 'fldDuNjSVTjYSPflP', 'fldUsIrhfylzAbfwJ'];

class Fail extends Exception {
  public int $status; public string $errCode; public array $extra;
  function __construct(int $status, string $code, string $message, array $extra = []) { parent::__construct($message); $this->status = $status; $this->errCode = $code; $this->extra = $extra; }
}
function antwoord(int $status, $body): void {
  http_response_code($status);
  header('content-type: application/json');
  header('cache-control: no-store');
  echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
// Leeg object blijft een object in JSON (anders wordt het [])
function obj($a) { return is_array($a) && !$a ? new stdClass : $a; }
function nuIso(): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'); }
function nuMs(): float { return microtime(true) * 1000; }
function isNum($v): bool { return is_int($v) || is_float($v); }

// ---------- kleine opslag op schijf (vervangt het geheugen van de Netlify-functie) ----------
// Bewaart mislukte inlogpogingen, PIN-pogingen, gebruikte authenticator-codes en een korte cache van inlogcodes.
function staat(callable $fn) {
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0700, true);
  $file = DATA_DIR . '/staat.json';
  $h = @fopen($file, 'c+');
  if (!$h) return $fn([])[1];
  flock($h, LOCK_EX);
  $s = json_decode((string)stream_get_contents($h), true);
  if (!is_array($s)) $s = [];
  [$s2, $res] = $fn($s);
  if ($s2 !== null) {
    // Oude gegevens opruimen (ouder dan 15 minuten)
    $grens = nuMs() - 15 * 60000;
    foreach (['fails', 'pinFails', 'usedTotp', 'users'] as $k) {
      foreach (($s2[$k] ?? []) as $kk => $v) { $t = is_array($v) ? ($v['t'] ?? 0) : $v; if ($t < $grens) unset($s2[$k][$kk]); }
    }
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode($s2));
  }
  flock($h, LOCK_UN); fclose($h);
  return $res;
}

// ---------- Airtable ----------
function queryString(array $q): string {
  $p = [];
  foreach ($q as $k => $v) {
    if (is_array($v)) { foreach ($v as $x) $p[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$x); }
    elseif ($v !== null) $p[] = rawurlencode((string)$k) . '=' . rawurlencode(is_bool($v) ? ($v ? 'true' : 'false') : (string)$v);
  }
  return $p ? '?' . implode('&', $p) : '';
}
function http(string $method, string $url, $body = null, int $timeout = 25): array {
  $ch = curl_init($url);
  $h = ['Authorization: Bearer ' . TOKEN, 'content-type: application/json'];
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  $txt = curl_exec($ch);
  if ($txt === false) { curl_close($ch); throw new Fail(503, 'server_unavailable', 'Airtable is niet bereikbaar.'); }
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return [$status, (string)$txt];
}
function at(string $method, string $path, array $opt = []) {
  $url = API_URL . '/' . BASE . '/' . $path . queryString($opt['query'] ?? []);
  [$status, $txt] = http($method, $url, array_key_exists('body', $opt) ? $opt['body'] : null);
  $data = json_decode($txt, true);
  if (!is_array($data)) $data = [];
  if ($status < 200 || $status >= 300) {
    $e = $data['error'] ?? null;
    $msg = is_array($e) ? ($e['message'] ?? $e['type'] ?? json_encode($e)) : ($e ?: "HTTP $status");
    if ($status === 429 || $status >= 500) throw new Fail(503, 'server_unavailable', (string)$msg);
    throw new Fail(502, 'tool_error', (string)$msg);
  }
  return $data;
}
function out(array $r): array { $o = ['id' => $r['id'] ?? null]; if (isset($r['createdTime'])) $o['createdTime'] = $r['createdTime']; $o['cellValuesByFieldId'] = obj($r['fields'] ?? []); return $o; }
function cells(array $r): array { $c = $r['cellValuesByFieldId']; return is_array($c) ? $c : (array)$c; }
function stempelVan($json): string { $d = json_decode((string)($json ?? ''), true); return is_array($d) ? (string)($d['S']['stempel'] ?? '') : ''; }
function lijst(string $table, array $query): array {
  $res = at('GET', $table, ['query' => array_merge(['returnFieldsByFieldId' => 'true'], $query)]);
  return array_map('out', $res['records'] ?? []);
}
function listAll(string $table, array $query, int $max = 3000): array {
  $all = []; $offset = null;
  do {
    $q = array_merge(['returnFieldsByFieldId' => 'true', 'pageSize' => 100], $query);
    if ($offset) $q['offset'] = $offset;
    $res = at('GET', $table, ['query' => $q]);
    $all = array_merge($all, array_map('out', $res['records'] ?? [])); $offset = $res['offset'] ?? null;
  } while ($offset && count($all) < $max);
  return $all;
}

// Zoektekst veilig in een Airtable-formule zetten
function str($s): string { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$s) . '"'; }
// Telefoonnummer: alleen cijfers, zonder 0031/+31/0 vooraan, zodat 06…, +316… en 00316… elkaar vinden
function phoneDigits($s): string {
  $d = preg_replace('/\D/', '', (string)$s);
  if (str_starts_with($d, '0031')) $d = substr($d, 4);
  elseif (str_starts_with($d, '31') && strlen($d) >= 11) $d = substr($d, 2);
  if (str_starts_with($d, '0') && strlen($d) >= 9) $d = substr($d, 1);
  return $d;
}
function terms($q): array {
  $s = mb_substr(trim(mb_strtolower((string)($q ?? ''))), 0, 100);
  if (preg_match('/^[\d\s+()\-\/.]+$/', $s) && strlen(preg_replace('/\D/', '', $s)) >= 9) return [phoneDigits($s)];
  $ts = array_slice(array_values(array_filter(preg_split('/\s+/u', $s), fn($t) => $t !== '')), 0, 5);
  return array_map(function ($t) { $d = preg_replace('/\D/', '', $t); return preg_match('/^[\d+()\-\/.]+$/', $t) && strlen($d) >= 3 ? $d : $t; }, $ts);
}
function allIn(string $hay, array $ts): string { return 'AND(' . implode(',', array_map(fn($t) => 'FIND(' . str($t) . ",$hay)", $ts)) . ')'; }
function isRec($v): bool { return is_string($v) && preg_match('/^rec[A-Za-z0-9]{14}$/', $v) === 1; }

// ---------- inloggen ----------
function normCode($c): string { return substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($c ?? ''))), 0, 32); }
const CODE_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // zonder 0/O, 1/I/L
function newCode(): string {
  $s = ''; foreach (str_split(random_bytes(8)) as $b) $s .= CODE_CHARS[ord($b) % strlen(CODE_CHARS)];
  return substr($s, 0, 4) . '-' . substr($s, 4);
}
function vkUser(array $r): array { $f = $r['fields'] ?? []; return ['id' => $r['id'], 'naam' => $f[VK['naam']] ?? '', 'rol' => $f[VK['rol']] ?? 'Verkoper', 'pinNodig' => !empty($f[VK['pinNodig']]), 'opslag' => opslagVan($f[VK['opslag']] ?? 0)]; }
function whoIs($rawCode): ?array {
  $code = normCode($rawCode);
  if ($code === '') return null;
  if ($code === normCode(ACCESS_CODE)) return ['id' => null, 'naam' => 'Beheer', 'rol' => 'Beheerder', 'nood' => true, 'pinNodig' => false, 'opslag' => 0];
  $key = hash('sha256', $code);
  $c = staat(fn($s) => [null, $s['users'][$key] ?? null]);
  if ($c && nuMs() - $c['t'] < 30000) return $c['user'];
  $res = at('GET', T['vk'], ['query' => [
    'returnFieldsByFieldId' => 'true', 'maxRecords' => 1, 'fields[]' => [VK['naam'], VK['rol'], VK['pinNodig'], VK['opslag']],
    'filterByFormula' => 'AND({Actief},REGEX_REPLACE(UPPER({Code}&""),"[^A-Z0-9]","")=' . str($code) . ')',
  ]]);
  $recs = $res['records'] ?? [];
  $user = $recs && !empty($recs[0]['fields'][VK['naam']]) ? vkUser($recs[0]) : null;
  staat(function ($s) use ($key, $user) { $s['users'][$key] = ['user' => $user, 't' => nuMs()]; return [$s, null]; });
  return $user;
}
function wisUserCache(): void { staat(function ($s) { $s['users'] = []; return [$s, null]; }); }
function isAdmin(?array $u): bool { return ($u['rol'] ?? '') === 'Beheerder'; }
// Controleur (eindbezoek na het inmeten): ziet en wijzigt alle orders, maar maakt geen nieuwe
function isCtrl(?array $u): bool { return ($u['rol'] ?? '') === 'Controleur'; }
function alleOrders(?array $u): bool { return isAdmin($u) || isCtrl($u); }

// ---------- Google Authenticator (TOTP, RFC 6238) ----------
const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
function b32enc(string $buf): string { $bits = 0; $val = 0; $o = ''; foreach (str_split($buf) as $ch) { $val = (($val << 8) | ord($ch)) & 0xffff; $bits += 8; while ($bits >= 5) { $o .= B32[($val >> ($bits - 5)) & 31]; $bits -= 5; } } if ($bits > 0) $o .= B32[($val << (5 - $bits)) & 31]; return $o; }
function b32dec($s): string { $bits = 0; $val = 0; $o = ''; foreach (str_split(preg_replace('/[^A-Z2-7]/', '', strtoupper((string)$s))) as $ch) { if ($ch === '') continue; $val = (($val << 5) | strpos(B32, $ch)) & 0xffff; $bits += 5; if ($bits >= 8) { $o .= chr(($val >> ($bits - 8)) & 255); $bits -= 8; } } return $o; }
function totpAt(string $secret, int $counter): string {
  $h = hash_hmac('sha1', pack('J', $counter), b32dec($secret), true);
  $o = ord($h[19]) & 15;
  $n = unpack('N', substr($h, $o, 4))[1] & 0x7fffffff;
  return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}
function totpOk($secret, $code): bool {
  $code = preg_replace('/\D/', '', (string)($code ?? ''));
  if (!$secret || strlen($code) !== 6) return false;
  $c = intdiv((int)floor(nuMs()), 30000);
  foreach ([0, -1, 1] as $d) {
    if (!hash_equals(totpAt((string)$secret, $c + $d), $code)) continue;
    $key = hash('sha256', $secret . ':' . ($c + $d));
    // Een code werkt maar één keer
    $nieuw = staat(function ($s) use ($key) { if (isset($s['usedTotp'][$key])) return [null, false]; $s['usedTotp'][$key] = nuMs(); return [$s, true]; });
    if ($nieuw) return true;
  }
  return false;
}
// Catalogus: pakketten, opties, leveranciers, onderdelen en de Exact-prijzen
function catalogus(): array {
  $pak = lijst(T['pak'], ['pageSize' => 50, 'fields[]' => PAK_FIELDS]);
  $upg = lijst(T['upg'], ['pageSize' => 100, 'fields[]' => UPG_FIELDS]);
  try { $lev = lijst(T['lev'], ['pageSize' => 20, 'fields[]' => ['fldPZgN0Qewbc5BQP', 'fldnqmFcifUQNZti3', 'fldxiPnZZIWgpgG8K', 'flduzpHmvYZp6NYt0']]); } catch (Throwable $e) { $lev = []; }
  try { $ond = lijst(T['ond'], ['pageSize' => 100, 'fields[]' => ['fldtL67vGDL10ohdI', 'fldKR9PpoYcRd75ec']]); } catch (Throwable $e) { $ond = []; }
  // Prijzen uit Exact (via de sync in Artikelen) voor pakketten en opties met een Exact artikelcode
  $codes = [];
  foreach ($pak as $r) $codes[] = cells($r)['fldetoKVHYvjNznUh'] ?? '';
  foreach ($upg as $r) $codes[] = cells($r)['fldAAC4Ezm2nJ0l63'] ?? '';
  $codes = array_slice(array_values(array_unique(array_filter(array_map(fn($c) => trim(jsString($c ?? '')), $codes), fn($c) => $c !== ''))), 0, 80);
  $exact = [];
  if ($codes) {
    try { $arts = lijst(T['art'], ['filterByFormula' => 'OR(' . implode(',', array_map(fn($c) => '{Code}=' . str($c), $codes)) . ')', 'fields[]' => ['fldrHdHMKvcA6PX4I', 'fld2sKAFzfXXjvQZw', 'fldn9o5SSIjqjCQod', 'fldwGNsfp08cwG49X', 'fld66bhS7SRJYI39U']]); } catch (Throwable $e) { $arts = []; }
    foreach ($arts as $a) {
      $v = cells($a);
      if (empty($v['fld66bhS7SRJYI39U'])) $exact[jsString($v['fldrHdHMKvcA6PX4I'] ?? 'undefined')] = ['prijs' => $v['fld2sKAFzfXXjvQZw'] ?? null, 'kost' => $v['fldn9o5SSIjqjCQod'] ?? null, 'per' => $v['fldwGNsfp08cwG49X'] ?? ''];
    }
  }
  return ['pak' => $pak, 'upg' => $upg, 'lev' => $lev, 'ond' => $ond, 'exact' => obj($exact)];
}

// ---------- marge op de server ----------
/* De kostprijzen komen hier uit Airtable, niet uit de browser: een aangepaste browser kan de goedkeuring
   onder 35% zo niet omzeilen. Zelfde regels als totals() in index.html en kostprijsVan in api.mjs: samen wijzigen.
   Uitkomst: de kostprijs van de hele order, of null als die niet volledig bekend is. */
const TOT_VELD = 'fldYdNEpk7qan0wif';
const EUR_VELD = 'fldljWPPlsWoqx5Ks';
const MODEL = ['Badkamer renovatie' => 'badkamer', 'Badkamer realisatie' => 'badkamer', 'Toilet renovatie' => 'toilet', 'Tegelvloer' => 'vloer', 'Slabdeal' => 'materiaal', 'Losse afname' => 'materiaal'];
const SAN = [
  'meubel' => ['badmeubel', 'wastafel', 'kraan', 'clickwaste', 'spiegel', 'kolomkast'],
  'douche' => ['inloopdouche', 'douchecabine', 'doucheset', 'douchegoot', 'radiator'],
  'sunshower' => ['sunshower'], 'bad' => ['bad', 'badkraan'],
  'toilet' => ['onderblok', 'toiletset', 'fontein', 'fonteinkraan', 'fonteinsifon'],
  'toiletRen' => ['fontein', 'fonteinkraan', 'clickwaste', 'fonteinsifon', 'spiegel', 'fonteinkast', 'toiletset', 'bidet'],
  'tegels' => ['vloertegel', 'wandtegel', 'accenttegel'],
];
function rnd($n) { return floor($n + 0.5); }
function r2($n): float { return rnd($n * 100) / 100; }
function getal($v): float { if (is_bool($v)) return $v ? 1 : 0; if (is_string($v)) $v = is_numeric(trim($v)) ? (float)$v : 0; return is_int($v) || is_float($v) ? (float)$v : 0; }
function lijstje($v): array { return is_array($v) ? array_values($v) : []; }
function keuzeNaam($v) { return is_array($v) ? ($v['name'] ?? '') : $v; }

function kostprijsVan(array $S, array $cat, array $arts, $opslag): ?float {
  $factor = 1 + max(0, min(50, getal($opslag))) / 100;
  $x = fn($n) => $n !== null && $n > 0 ? r2($n * $factor) : $n;
  $exactAlle = (array)($cat['exact'] ?? []);
  $exact = function ($code) use ($exactAlle) {
    $e = $exactAlle[trim((string)($code ?? ''))] ?? null;
    return $e && getal($e['prijs'] ?? 0) > 0 ? ['prijs' => r2($e['prijs'] * 1.21), 'kost' => getal($e['kost'] ?? 0) > 0 ? r2($e['kost'] * 1.21) : null] : null;
  };
  $prijzen = function ($c, $code, $prijs, $kost) use ($exact, $x) {
    $e = $exact($c[$code] ?? '');
    return ['prijs' => $x($e ? $e['prijs'] : getal($c[$prijs] ?? 0)), 'kost' => $x($e['kost'] ?? (getal($c[$kost] ?? 0) > 0 ? getal($c[$kost]) : null))];
  };
  $pakken = [];
  foreach ($cat['pak'] as $r) {
    $c = cells($r);
    if (empty($c['fldS6b5ve0WtMXNEs'])) continue;
    $pakken[] = ['id' => $r['id'], 'code' => (string)($c['fld9XRHFtLPfh1m3Z'] ?? ''), 'deal' => keuzeNaam($c['fldnG4eQgqAsOJagG'] ?? null) ?: 'Badkamer', 'extras' => getal($c['fldDQa6SKW3D2F50k'] ?? -1),
      'margeSch' => isNum($c['fldHlGFEo1nqxCtEe'] ?? null) ? $c['fldHlGFEo1nqxCtEe'] : null] + $prijzen($c, 'fldetoKVHYvjNznUh', 'fldKNIzZpisWllX38', 'fld8NnCzMGqktU1jF');
  }
  usort($pakken, fn($a, $b) => strcmp($a['code'], $b['code']));
  $upgrades = [];
  foreach ($cat['upg'] as $r) {
    $c = cells($r);
    if (empty($c['fldIsPzOIRrO5sBoC'])) continue;
    $upgrades[] = ['id' => $r['id'], 'naam' => (string)($c['fldmupd1lBOG6Qsej'] ?? ''), 'deals' => array_values(array_filter(array_map('keuzeNaam', lijstje($c['fldRaFahswCddshXf'] ?? null))))]
      + $prijzen($c, 'fldAAC4Ezm2nJ0l63', 'fldUiwjN9eW7eJTTP', 'fld8VP4m7rrSVVx7B');
  }
  $budget = []; $niveau = [];
  foreach (lijstje($cat['ond'] ?? null) as $r) { $c = cells($r); if (!empty($c['fldtL67vGDL10ohdI']) && getal($c['fldKR9PpoYcRd75ec'] ?? 0) > 0) $budget[$c['fldtL67vGDL10ohdI']] = $x(getal($c['fldKR9PpoYcRd75ec'])); }
  foreach (lijstje($cat['lev'] ?? null) as $r) { $c = cells($r); if (!empty($c['flduzpHmvYZp6NYt0'])) $niveau[$r['id']] = getal($c['fldnqmFcifUQNZti3'] ?? 0); }
  $artikel = function ($id) use ($arts, $factor) {
    $c = is_string($id) ? ($arts[$id] ?? null) : null;
    if ($c === null) return null;
    $incl = fn($n) => getal($n) > 0 ? r2(getal($n) * 1.21 * $factor) : null;
    return ['prijs' => $incl($c['fld2sKAFzfXXjvQZw'] ?? 0), 'kost' => $incl($c['fldn9o5SSIjqjCQod'] ?? 0)];
  };

  // Eén deel van de order (deal, pakket, opties, producten); null = kostprijs niet volledig bekend
  $deel = function (array $s) use ($S, $pakken, $upgrades, $budget, $niveau, $artikel): ?float {
    $dealNaam = (string)($s['deal'] ?? '');
    $m = MODEL[$dealNaam] ?? null;
    if (!$m) return null;
    $actief = function ($g) use ($m, $s, $dealNaam) {
      if ($g === 'tegels') return true;
      if ($g === 'toiletRen') return $m === 'toilet';
      if ($g === 'sunshower') return $m === 'badkamer';
      if ($m === 'toilet' || $m === 'vloer') return false;
      if ($m === 'materiaal') return true;
      if ($g === 'bad') return !empty($s['bad']);
      if ($g === 'toilet') return !empty($s['toilet']) || $dealNaam === 'Toilet renovatie';
      return true;
    };
    $extra = lijstje($s['tegelsExtra'] ?? null);
    $ruimtes = array_map(fn($r) => 'tegels@' . ($r['id'] ?? ''), lijstje($s['ruimtes'] ?? null));
    $rijen = [];
    foreach (SAN as $g => $basis) if ($actief($g)) foreach ($basis as $t) {
      $rijen[] = [$t, $g];
      foreach ($extra as $e) if ((($e['groep'] ?? '') ?: 'tegels') === $g && ($e['type'] ?? null) === $t) $rijen[] = [(string)($e['key'] ?? ''), $g];
    }
    foreach ($ruimtes as $g) foreach ($extra as $e) if (($e['groep'] ?? null) === $g) $rijen[] = [(string)($e['key'] ?? ''), $g];
    $gekozen = function ($mode) use ($rijen, $s) {
      $uit = [];
      foreach ($rijen as [$key, $g]) { $k = $s['san'][$key] ?? null; if (is_array($k) && ($k['mode'] ?? null) === $mode) $uit[] = ['key' => (string)$key, 'g' => $g, 's' => $k]; }
      return $uit;
    };
    $groepActief = fn($g) => is_string($g) && isset(SAN[$g]) ? $actief($g) : in_array($g, $ruimtes, true);
    $eigenSom = 0;
    foreach (lijstje($s['overig'] ?? null) as $o) {
      $g = $o['groep'] ?? null;
      if (trim((string)($o['naam'] ?? '')) === '' || !($g === 'opties' ? $m !== 'materiaal' : ($groepActief($g) && $m !== 'materiaal' && getal($o['prijs'] ?? 0) > 0))) continue;
      $v = r2(max(1, getal($o['aantal'] ?? 0) ?: 1) * max(0, getal($o['prijs'] ?? 0)));
      if ($v > 0) $eigenSom += $v;
    }

    if ($m === 'materiaal') {
      $kost = 0;
      foreach ($gekozen('weet') as $r) {
        $a = $artikel($r['s']['prodId'] ?? null); $n = getal($r['s']['aantal'] ?? 0) ?: 1;
        if (($a['prijs'] ?? 0) > 0) { if (!(($a['kost'] ?? 0) > 0)) return null; $kost += $n * $a['kost']; }
        elseif (getal($r['s']['prijs'] ?? 0) > 0) return null;
      }
      foreach (lijstje($s['overig'] ?? null) as $o) if (($o['groep'] ?? null) !== 'opties' && $groepActief($o['groep'] ?? null) && getal($o['prijs'] ?? 0) > 0) $kost += max(1, getal($o['aantal'] ?? 0) ?: 1) * getal($o['prijs']);
      return $kost > 0 ? r2($kost) : null;
    }
    if ($m === 'vloer') {
      $v = is_array($s['vloer'] ?? null) ? $s['vloer'] : [];
      $pak = null;
      foreach ($pakken as $p) if ($p['id'] === ($v['pak'] ?? null) && $p['deal'] === 'Tegelvloer') { $pak = $p; break; }
      $m2 = getal($v['m2'] ?? 0); $snij = ($v['visgraat'] ?? '') === 'ja' ? .2 : (($v['visgraat'] ?? '') === 'nee' ? .1 : 0);
      $m2tot = r2($m2 * (1 + $snij)); $prijs = $pak ? r2($m2tot * $pak['prijs']) : 0;
      $basis = !$pak || !$prijs ? null : ($pak['kost'] ? r2($m2tot * $pak['kost']) : ($pak['margeSch'] !== null ? r2($prijs * (1 - $pak['margeSch'])) : null));
      if (!$basis) return null;
      $kost = $basis;
      $opNaam = function ($n) use ($upgrades) { foreach ($upgrades as $u) if (mb_strtolower($u['naam']) === mb_strtolower($n)) return $u; return null; };
      $regel = function ($u, $q) use (&$kost) { $kost += $u['kost'] > 0 ? r2($u['kost'] * $q) : r2($q * $u['prijs']); };
      $plint = !empty($v['plinten']) && !empty($v['plType']) ? $opNaam('Plinten ' . $v['plType']) : null;
      if ($plint && getal($v['plM'] ?? 0) > 0) $regel($plint, r2(getal($v['plM']) * 1.1));
      $warm = !empty($v['vv']) && !empty($v['ondergrond']) ? $opNaam('Vloerverwarming ' . $v['ondergrond']) : null;
      if ($warm && $m2 > 0) $regel($warm, max(1, rnd($m2 / 10)));
      return r2($kost + $eigenSom);
    }
    $n = (!empty($s['toilet']) ? 1 : 0) + (!empty($s['bad']) ? 1 : 0);
    $pak = null;
    if ($m === 'toilet') { foreach ($pakken as $p) if ($p['deal'] === 'Toilet renovatie') { $pak = $p; break; } }
    else {
      foreach ($pakken as $p) if ($p['deal'] === 'Badkamer' && $p['extras'] == $n) { $pak = $p; break; }
      if (!$pak) foreach ($pakken as $p) if ($p['deal'] === 'Badkamer' && $p['code'] === ['A', 'B', 'C'][$n]) { $pak = $p; break; }
    }
    if (!$pak || !($pak['kost'] > 0)) return null;
    if ($m === 'toilet' && !(getal($s['budget'] ?? 0) > 0)) return null;
    $kost = $pak['kost'] + $eigenSom;
    $weet = $gekozen('weet');
    $zon = 0;
    if ($m === 'badkamer') foreach ($weet as $r) if ($r['g'] === 'sunshower') $zon += getal($r['s']['aantal'] ?? 0) ?: 1;
    foreach ($upgrades as $u) {
      if (!in_array($dealNaam, $u['deals'] ?: ['Badkamer renovatie', 'Badkamer realisatie'], true)) continue;
      $q = $zon && preg_match('/montage sunshower/i', $u['naam']) ? $zon : getal($s['upg'][$u['id']] ?? 0);
      if ($q > 0 && $u['prijs'] * $q > 0) { if (!($u['kost'] > 0)) return null; $kost += r2($u['kost'] * $q); }
    }
    // Afroep: een upgrade die intussen uit de catalogus is, telt nog wel mee in de prijs maar heeft geen kostprijs meer
    if (!empty($S['afroep']) && !empty($s['deelId'])) foreach (lijstje($S['afroep']['basis']['delen'] ?? null) as $d) {
      if (($d['id'] ?? null) !== $s['deelId']) continue;
      foreach (is_array($d['upg'] ?? null) ? $d['upg'] : [] as $id => $u)
        if (getal($s['upg'][$id] ?? 0) > 0 && getal($u['prijs'] ?? 0) > 0 && !in_array((string)$id, array_column($upgrades, 'id'), true)) return null;
      break;
    }
    if ($m === 'badkamer') foreach ($weet as $r) {
      $a = $artikel($r['s']['prodId'] ?? null);
      if (!(($a['prijs'] ?? 0) > 0)) return null; // zonder prijs weten we niet of er een meerprijs is
      $type = explode('_', $r['key'])[0];
      $bud = str_contains($r['key'], '_') || $r['g'] === 'sunshower' ? 0 : ($budget[$type] ?? 0);
      $meer = max(0, r2((getal($r['s']['aantal'] ?? 0) ?: 1) * $a['prijs'] - $bud));
      if ($meer > 0) { if (!(($a['kost'] ?? 0) > 0)) return null; $kost += r2($meer * $a['kost'] / $a['prijs']); }
    }
    foreach ($gekozen('later') as $r) {
      $est = $budget[explode('_', $r['key'])[0]] ?? 0; $lev = $r['s']['lev'] ?? null;
      if ($est && is_string($lev) && isset($niveau[$lev])) $kost += rnd($est * $niveau[$lev]);
    }
    return $kost > 0 ? r2($kost) : null;
  };

  // Het deel dat open stond zit in de order zelf, de andere delen in secties
  $delen = lijstje($S['secties'] ?? null);
  $delen[] = array_merge($S, ['budget' => $S['klant']['budget'] ?? null]);
  $som = 0;
  foreach ($delen as $s) { $k = $deel(is_array($s) ? $s : []); if ($k === null) return null; $som += $k; }
  return r2($som);
}

// ['m','kost','tot'] van een order zoals hij wordt opgeslagen; null = niet te controleren (geen orderinhoud)
function margeServer(array $f, $opslag): ?array {
  $j = json_decode((string)($f[JSON_VELD] ?? ''), true);
  $S = is_array($j) ? ($j['S'] ?? null) : null;
  if (!is_array($S)) return null;
  $cat = catalogus();
  $ids = [];
  foreach (array_merge([$S], lijstje($S['secties'] ?? null)) as $s)
    foreach (is_array($s['san'] ?? null) ? $s['san'] : [] as $k) if (is_array($k) && isRec($k['prodId'] ?? null)) $ids[$k['prodId']] = true;
  $arts = [];
  foreach (array_chunk(array_slice(array_keys($ids), 0, 200), 50) as $deel) {
    $recs = lijst(T['art'], ['filterByFormula' => 'OR(' . implode(',', array_map(fn($id) => 'RECORD_ID()=' . str($id), $deel)) . ')', 'pageSize' => 100, 'fields[]' => ['fld2sKAFzfXXjvQZw', 'fldn9o5SSIjqjCQod']]);
    foreach ($recs as $r) $arts[$r['id']] = cells($r);
  }
  $kost = null;
  try { $kost = kostprijsVan($S, $cat, $arts, $opslag); } catch (Throwable $e) { error_log('badkamer marge: ' . $e->getMessage()); }
  $tot = getal($f[TOT_VELD] ?? 0);
  return ['kost' => $kost, 'tot' => $tot, 'm' => $kost !== null && $tot > 0 ? ($tot - $kost) / $tot : null];
}
function rond($m): float { return rnd($m * 1000) / 1000; }

// Welke beheerder hoort bij deze code? (alle actieve beheerders met een actieve authenticator)
function totpBeheerder($code): ?string {
  $recs = lijst(T['vk'], ['filterByFormula' => 'AND({Actief},{Rol}="Beheerder",{Authenticator actief})', 'fields[]' => [VK['naam'], VK['totp']]]);
  foreach ($recs as $r) { $c = cells($r); if (totpOk($c[VK['totp']] ?? null, $code)) return $c[VK['naam']] ?? null; }
  return null;
}
function newPin(): string { return str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT); }
function mustAdmin(array $u): void { if (!isAdmin($u)) throw new Fail(403, 'forbidden', 'Alleen voor beheerders.'); }
// Een verkoper mag alleen zijn eigen orders zien en wijzigen
function mustOwn(array $u, ?array $fields): void {
  if (alleOrders($u)) return;
  if (!$fields || (($fields[O['verkoperId']] ?? null) !== $u['id'] && !waarneemt($u, $fields))) throw new Fail(403, 'forbidden', 'Deze order is van een andere verkoper.');
}
// Geschiedenis bij wijzigingen van getekende orders: oude waarden en oude PDF's bewaren, niets gaat verloren
const HIST = ['wijzigingen' => 'fld4YG1SQMDZ0z1zq', 'oudeVersies' => 'fldfkGmRYq5fq8zBm'];
const HIST_VELDEN = [
  ['fldYdNEpk7qan0wif', 'totaal', 'eur'], ['fldE4mhMCb9lhqYY2', 'korting', 'eur'], ['fldZml0moCee9wDm4', 'omschrijving', ''],
  ['fldPv2MVjO8CGYNAx', 'deal', ''], ['fldrI2vyYjR0uCEJw', 'klantnaam', ''], ['fldVaakhfS7FR5nIg', 'adres', ''], ['fld4av3cWJCzsBFup', 'postcode', ''],
  ['fldZjfxnENfLIJpzG', 'plaats', ''], ['fldtjawfpDu2cE54a', 'telefoon', ''], ['fldvEDw2nDPaMpVWj', 'e-mail', ''], ['fldJwcYL3itv3lt8I', 'uitvoerperiode', ''],
];
function nlTijd(): string { return (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('j-n-Y, H:i'); }
// Getal zoals toLocaleString("nl-NL"): punt voor duizendtallen, komma, hoogstens 3 decimalen
function nlGetal($v): string {
  $n = (float)$v; $s = number_format(abs($n), 3, ',', '.'); $s = rtrim(rtrim($s, '0'), ',');
  return ($n < 0 && $s !== '0' ? '-' : '') . $s;
}
function jsString($v): string {
  if (is_bool($v)) return $v ? 'true' : 'false';
  if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (string)(int)$v;
  return (string)$v;
}
function toon($v, string $t): string {
  if ($v === null || $v === '') return 'leeg';
  if ($t === 'eur') return '€ ' . nlGetal($v);
  if (is_array($v)) return array_key_exists('name', $v) ? jsString($v['name']) : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  return jsString($v);
}
function wijzigRegel(array $oud, array $nieuw, string $wie): string {
  $d = [];
  foreach (HIST_VELDEN as [$id, $label, $t]) {
    if (!array_key_exists($id, $nieuw)) continue;
    $a = toon($oud[$id] ?? null, $t); $b = toon($nieuw[$id], $t);
    if ($a !== $b) $d[] = "$label: $a → $b";
  }
  return $d ? nlTijd() . " · $wie: " . implode('; ', $d) : '';
}

function getOrder(array $u, $id): array {
  if (!isRec($id)) throw new Fail(400, 'bad_request', 'Ongeldige order.');
  $r = at('GET', T['ord'] . '/' . $id, ['query' => ['returnFieldsByFieldId' => 'true']]);
  mustOwn($u, $r['fields'] ?? []);
  return $r;
}
function sellerOut(array $r): array {
  $c = cells($r);
  return ['id' => $r['id'], 'naam' => $c[VK['naam']] ?? '', 'code' => $c[VK['code']] ?? '', 'rol' => $c[VK['rol']] ?? 'Verkoper',
    'actief' => !empty($c[VK['actief']]), 'email' => $c[VK['email']] ?? '', 'tel' => $c[VK['tel']] ?? '',
    'login' => $c[VK['login']] ?? null, 'codeDatum' => $c[VK['codeDatum']] ?? null,
    'pin' => $c[VK['pin']] ?? '', 'pinNodig' => !empty($c[VK['pinNodig']]), 'totpActief' => !empty($c[VK['totpActief']]), 'opslag' => opslagVan($c[VK['opslag']] ?? 0)];
}
function pick($fields, array $allowed): array {
  if (!is_array($fields)) throw new Fail(400, 'bad_request', 'Geen velden.');
  foreach ($fields as $k => $v) if (!in_array((string)$k, $allowed, true)) throw new Fail(400, 'bad_request', "Veld $k mag niet worden geschreven.");
  return $fields;
}
function velden(array $r, array $keys): array {
  $o = []; foreach ($keys as $k) if (isset($r['fields'][$k]) || (array_key_exists($k, $r['fields'] ?? []) && $r['fields'][$k] !== null)) $o[$k] = $r['fields'][$k];
  return $o;
}
function uploadNaarAirtable(string $id, string $veld, string $contentType, string $data, string $name, string $fout): void {
  [$status, $txt] = http('POST', CONTENT_URL . '/' . BASE . "/$id/$veld/uploadAttachment", ['contentType' => $contentType, 'file' => $data, 'filename' => $name], 60);
  if ($status < 200 || $status >= 300) throw new Fail(502, 'tool_error', $fout . mb_substr($txt, 0, 200));
}
function schoneNaam($s, string $standaard): string { $n = mb_substr(preg_replace('/[^\w .,()\-]/', '', (string)($s ?? '')), 0, 120); return $n !== '' ? $n : $standaard; }

// ---------- acties ----------
$ACTIONS = [
  'ping' => function ($p, $u) {
    $totpActief = null; // alleen voor beheerders met een eigen code: is de authenticator al ingesteld?
    if ($u['id']) { try { $r = at('PATCH', T['vk'] . '/' . $u['id'], ['body' => ['fields' => [VK['login'] => nuIso()], 'returnFieldsByFieldId' => true]]); if ($u['rol'] === 'Beheerder') $totpActief = !empty($r['fields'][VK['totpActief']]); } catch (Throwable $e) {} }
    $me = ['id' => $u['id'], 'naam' => $u['naam'], 'rol' => $u['rol'], 'nood' => !empty($u['nood']), 'pinNodig' => !empty($u['pinNodig']), 'opslag' => $u['opslag'] ?? 0];
    if ($totpActief !== null) $me['totpActief'] = $totpActief;
    return ['ok' => true, 'me' => $me];
  },

  // Marge tonen: PIN controleren (5 fouten → 10 minuten wachten)
  'pinCheck' => function ($p, $u) {
    if (!$u['id'] || empty($u['pinNodig'])) return ['ok' => true];
    $f = staat(fn($s) => [null, $s['pinFails'][$u['id']] ?? null]);
    if ($f && $f['n'] >= 5 && nuMs() - $f['t'] < 10 * 60000) throw new Fail(429, 'too_many', 'Te vaak een verkeerde PIN. Probeer het over 10 minuten opnieuw.');
    $r = at('GET', T['vk'] . '/' . $u['id'], ['query' => ['returnFieldsByFieldId' => 'true']]);
    $pin = $r['fields'][VK['pin']] ?? '';
    if (jsString($p['pin'] ?? '') !== jsString($pin) || !$pin) {
      $n = ($f && nuMs() - $f['t'] < 10 * 60000 ? $f['n'] : 0) + 1;
      staat(function ($s) use ($u, $n) { $s['pinFails'][$u['id']] = ['n' => $n, 't' => nuMs()]; return [$s, null]; });
      throw new Fail(400, 'bad_request', 'Deze PIN klopt niet.');
    }
    staat(function ($s) use ($u) { unset($s['pinFails'][$u['id']]); return [$s, null]; });
    return ['ok' => true];
  },

  'pinWijzig' => function ($p, $u) {
    if (!$u['id']) throw new Fail(400, 'bad_request', 'Log in met je eigen code.');
    $nieuw = jsString($p['nieuw'] ?? '');
    if (!preg_match('/^\d{4}$/', $nieuw)) throw new Fail(400, 'bad_request', 'De nieuwe PIN moet uit 4 cijfers bestaan.');
    $r = at('GET', T['vk'] . '/' . $u['id'], ['query' => ['returnFieldsByFieldId' => 'true']]);
    $pin = $r['fields'][VK['pin']] ?? '';
    if ($pin && jsString($p['oud'] ?? '') !== jsString($pin)) throw new Fail(400, 'bad_request', 'Je huidige PIN klopt niet.');
    at('PATCH', T['vk'] . '/' . $u['id'], ['body' => ['fields' => [VK['pin'] => $nieuw]]]);
    return ['ok' => true];
  },

  'catalog' => fn($p, $u) => catalogus(),

  'searchKlant' => function ($p, $u) {
    $ts = terms($p['q'] ?? '');
    if (!$ts || mb_strlen(implode('', $ts)) < 2) return ['records' => []];
    $hay = 'LOWER({Naam}&" "&{Code}&" "&{E-mail}&" "&{Postcode}&" "&SUBSTITUTE({Postcode}&""," ","")&" "&REGEX_REPLACE({Telefoon}&"","[^0-9]",""))';
    $limit = is_numeric($p['limit'] ?? null) && (float)$p['limit'] ? (float)$p['limit'] : 8;
    return ['records' => lijst(T['rel'], ['filterByFormula' => 'AND(NOT({Verwijderd in Exact}),' . allIn($hay, $ts) . ')', 'maxRecords' => jsString(min($limit, 10)), 'fields[]' => REL_FIELDS])];
  },

  'searchArtikel' => function ($p, $u) {
    $ts = terms($p['q'] ?? '');
    if (!$ts || mb_strlen(implode('', $ts)) < 2) return ['records' => []];
    // Zoeken in code, omschrijving, zoekcode, extra omschrijving en barcode; tot 100 resultaten
    $hay = 'LOWER({Code}&" "&{Omschrijving}&" "&{Zoekcode}&" "&{Extra omschrijving}&" "&{Barcode})';
    // Alleen de groep van het onderdeel (geen tegels onder Bad); zonder groep beide
    $g = $p['groep'] ?? null;
    $inGroep = in_array($g, ['Sanitair', 'Tegels'], true) ? '{Artikelgroep}="' . $g . '"' : 'OR({Artikelgroep}="Sanitair",{Artikelgroep}="Tegels")';
    return ['records' => lijst(T['art'], ['filterByFormula' => 'AND(NOT({Verwijderd in Exact}),' . $inGroep . ',' . allIn($hay, $ts) . ')', 'maxRecords' => 100, 'fields[]' => ART_FIELDS])];
  },

  'saveOrder' => function ($p, $u) {
    $f = pick($p['fields'] ?? null, ORD_WRITE);
    $id = $p['id'] ?? null;
    if ($id !== null && !isRec($id)) throw new Fail(400, 'bad_request', 'Ongeldige order.');
    // Een nieuwe order die dit apparaat al eerder stuurde (antwoord kwijt, pagina herladen): bijwerken, niet dubbel aanmaken
    $sleutel = $p['sleutel'] ?? null;
    if (!$id && is_string($sleutel) && preg_match('/^[a-z0-9]{10,40}$/D', $sleutel)) {
      // Mislukt het zoeken, dan toch opslaan: een order mag hierop nooit blijven hangen
      try { $al = lijst(T['ord'], ['filterByFormula' => 'FIND(' . str($sleutel) . ',{Formulierdata}&"")', 'maxRecords' => 1]); }
      catch (Throwable $e) { $al = []; }
      if ($al) $id = $al[0]['id'];
    }
    if (!$id && isCtrl($u)) throw new Fail(403, 'forbidden', 'Een controleur kan geen nieuwe order maken. Open een bestaande order via Alle orders.');
    $bestaand = null;
    if ($id) {
      // Bestaande order: alleen de eigen order, en de verkoper blijft wie hem gemaakt heeft
      $bestaand = getOrder($u, $id);
      nietGeannuleerd($bestaand);
      unset($f[O['verkoper']]);
    } else {
      // De verkoper komt van de inlogcode, nooit uit de browser
      $f[O['verkoper']] = $u['naam'];
      if ($u['id']) $f[O['verkoperId']] = $u['id'];
      $f[ORD_OPSLAG] = $u['opslag'] ?? 0;
    }
    if (!empty($f[O['status']]) && $f[O['status']] !== 'Concept' && $f[O['status']] !== 'Getekend') throw new Fail(400, 'bad_request', 'Ongeldige status.');
    if (!empty($p['auto'])) {
      // Automatisch bewaren raakt alleen concepten en overschrijft nooit werk van een ander apparaat
      if (($f[O['status']] ?? null) !== 'Concept') throw new Fail(400, 'bad_request', 'Alleen concepten worden automatisch bewaard.');
      if ($bestaand) {
        if (($bestaand['fields'][O['status']] ?? null) !== 'Concept') throw new Fail(409, 'conflict', 'Deze order is al getekend. Wijzigingen worden niet automatisch bewaard.');
        if (($bestaand['fields'][GK['status']] ?? null) === 'Aangevraagd') throw new Fail(409, 'bad_request', 'Deze order wacht op goedkeuring.');
        $stempel = stempelVan($bestaand['fields'][JSON_VELD] ?? null);
        $basis = $p['basis'] ?? null;
        if ($stempel !== '' && !(is_array($basis) && in_array($stempel, $basis, true))) throw new Fail(409, 'conflict', 'Deze order is op een ander apparaat gewijzigd.');
      }
    }
    // Marge onder 35%, of korting terwijl de marge nog onbekend is (kostprijs ontbreekt):
    // tekenen kan alleen met goedkeuring van een beheerder. De server rekent de marge zelf uit.
    if (($f[O['status']] ?? null) === 'Getekend') {
      $korting = isNum($f[KORTING_VELD] ?? null) ? (float)$f[KORTING_VELD] : 0;
      $zei = isNum($f[MARGE_VELD] ?? null) ? $f[MARGE_VELD] : null;
      $c = margeServer($f, $bestaand ? ($bestaand['fields'][ORD_OPSLAG] ?? 0) : ($f[ORD_OPSLAG] ?? 0));
      $m = $c['m'] ?? null;
      $mOk = $m !== null;
      // Wat de browser zelf over de marge zegt, telt alleen nog als waarschuwing (onder 35%)
      $zeiLaag = $zei !== null && $zei < MIN_MARGE;
      $nodig = !$c || ($mOk ? $m < MIN_MARGE : $korting > 0 || $zeiLaag);
      $opgeslagen = $mOk ? rond($m) : ($zeiLaag ? $zei : null);
      if ($opgeslagen !== null) $f[MARGE_VELD] = $opgeslagen; elseif ($bestaand) $f[MARGE_VELD] = null; else unset($f[MARGE_VELD]);
      if ($mOk) $f[EUR_VELD] = (int)rnd(($c['tot'] - $c['kost']) / 1.21);
      elseif ($opgeslagen === null) { if ($bestaand) $f[EUR_VELD] = null; else unset($f[EUR_VELD]); }
      if ($nodig) {
        $g = $bestaand['fields'] ?? [];
        $versie = gkVersie($f);
        $marge = $mOk ? $m : ($zeiLaag ? $zei : null);
        $alGoed = ($g[GK['status']] ?? null) === 'Goedgekeurd' && $versie !== '' && ($g[GK['versie']] ?? null) === $versie && isNum($g[GK['marge']] ?? null) && ($marge === null || $marge >= $g[GK['marge']] - 0.0005);
        if (!$alGoed) {
          $totp = $p['totp'] ?? null;
          $door = $totp ? totpBeheerder($totp) : null;
          if (!$door) throw new Fail(403, 'goedkeuring', $totp ? 'De code van de manager klopt niet of is al gebruikt.' : 'Deze order heeft goedkeuring van het management nodig.', ['marge' => $m]);
          $f[GK['status']] = 'Goedgekeurd'; $f[GK['marge']] = $marge !== null ? rond($marge) : 0; $f[GK['versie']] = $versie; $f[GK['door']] = $door . ' (code)'; $f[GK['op']] = nuIso(); $f[GK_HIST] = histRegel($g[GK_HIST] ?? null, 'Goedgekeurd met code van ' . $door, $marge, '');
        }
      }
    }
    // Een bestaande klantkoppeling nooit leegmaken: automation 7 koppelt nieuwe klanten na het versturen,
    // en het formulier weet dat bij het bewerken niet altijd
    $REL = 'fldzdF2SMp78jWJCC';
    if ($bestaand && array_key_exists($REL, $f) && is_array($f[$REL]) && !$f[$REL] && !empty($bestaand['fields'][$REL])) unset($f[$REL]);
    // Wijziging van een getekende order: oude waarden bewaren in 'Wijzigingen' (nieuwste bovenaan)
    if ($bestaand && ($bestaand['fields'][O['status']] ?? null) === 'Getekend') {
      $regel = wijzigRegel($bestaand['fields'], $f, $u['naam'] ?: 'onbekend');
      if ($regel) $f[HIST['wijzigingen']] = mb_substr(trim($regel . "\n" . ($bestaand['fields'][HIST['wijzigingen']] ?? '')), 0, 90000);
    }
    $r = $id
      ? at('PATCH', T['ord'] . '/' . $id, ['body' => ['fields' => obj($f), 'typecast' => true, 'returnFieldsByFieldId' => true]])
      : at('POST', T['ord'], ['body' => ['records' => [['fields' => obj($f)]], 'typecast' => true, 'returnFieldsByFieldId' => true]])['records'][0];
    // Ordernummer is een formule: opnieuw ophalen zodat het zeker mee komt
    $full = at('GET', T['ord'] . '/' . $r['id'], ['query' => ['returnFieldsByFieldId' => 'true']]);
    return ['records' => [out(['id' => $full['id'], 'createdTime' => $full['createdTime'] ?? null, 'fields' => velden($full, ORD_READ)])]];
  },

  'createLines' => function ($p, $u) {
    $records = $p['records'] ?? null;
    if (!is_array($records) || !$records || count($records) > 10) throw new Fail(400, 'bad_request', '1 tot 10 regels per keer.');
    $recs = array_map(fn($r) => ['fields' => obj(pick(is_array($r) ? ($r['fields'] ?? null) : null, REG_WRITE))], array_values($records));
    $orderIds = array_values(array_unique(array_map(fn($r) => ((array)$r['fields'])['fldmLe18tpTrsBqjU'][0] ?? null, $recs), SORT_REGULAR));
    foreach ($orderIds as $x) if (!isRec($x)) throw new Fail(400, 'bad_request', 'Elke regel hoort bij een order.');
    foreach ($orderIds as $oid) getOrder($u, $oid);
    $res = at('POST', T['reg'], ['body' => ['records' => $recs, 'typecast' => true]]);
    return ['ids' => array_map(fn($r) => $r['id'], $res['records'] ?? [])];
  },

  'deleteLines' => function ($p, $u) {
    $ids = $p['ids'] ?? null;
    if (!is_array($ids) || !$ids || count($ids) > 10 || count(array_filter($ids, 'isRec')) !== count($ids)) throw new Fail(400, 'bad_request', '1 tot 10 regels per keer.');
    $ids = array_values($ids);
    if (!alleOrders($u)) {
      $lines = lijst(T['reg'], ['filterByFormula' => 'OR(' . implode(',', array_map(fn($x) => 'RECORD_ID()=' . str($x), $ids)) . ')', 'fields[]' => ['fldmLe18tpTrsBqjU']]);
      foreach (array_unique(array_map(fn($l) => cells($l)['fldmLe18tpTrsBqjU'][0] ?? null, $lines), SORT_REGULAR) as $oid) getOrder($u, $oid);
    }
    at('DELETE', T['reg'], ['query' => ['records[]' => $ids]]);
    return ['ok' => true];
  },

  // Getekende order klaarzetten voor automation 7 (pas nadat de regels zijn opgeslagen)
  'exactKlaar' => function ($p, $u) {
    $id = $p['id'] ?? null;
    $r = getOrder($u, $id);
    nietGeannuleerd($r);
    if (($r['fields']['fldhkfLpjUt04onwS'] ?? null) !== 'Getekend') throw new Fail(400, 'bad_request', 'Alleen getekende orders gaan naar Exact.');
    // Staat de order al in Exact, dan is dit een wijziging: automation 7 werkt de bestaande Exact-order bij
    if (($r['fields']['fld5HHPPO2QaKZMUn'] ?? null) === 'Bezig') throw new Fail(409, 'bad_request', 'Exact is nog bezig met deze order. Probeer het zo opnieuw.');
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['fields' => ['fld5HHPPO2QaKZMUn' => 'Klaar voor Exact'], 'typecast' => true]]);
    return ['ok' => true, 'wijziging' => !empty($r['fields']['fld39NWuhp7DKmrus'])];
  },

  'orderStatus' => function ($p, $u) {
    $r = getOrder($u, $p['id'] ?? null);
    $f = $r['fields'] ?? [];
    return ['goedkeuring' => ['status' => ($f[GK['status']] ?? '') ?: '', 'marge' => $f[GK['marge']] ?? null, 'door' => ($f[GK['door']] ?? '') ?: '', 'reactie' => ($f[GK['reactie']] ?? '') ?: '', 'versie' => ($f[GK['versie']] ?? '') ?: ''],
      'nr' => $f['fldy7Jq2dzAHhb6rO'] ?? null, 'relatie' => ($f['fldzdF2SMp78jWJCC'] ?? [])[0] ?? null, 'exact' => ($f['fld5HHPPO2QaKZMUn'] ?? '') ?: '', 'melding' => ($f['flda28DE4BREpa9wj'] ?? '') ?: '', 'klantmail' => ($f['fld3DgCfcj4TUOwyw'] ?? '') ?: ''];
  },

  // PDF met ordernummer bij de order zetten; daarna (optioneel) de klantmail klaarzetten
  'uploadPdf' => function ($p, $u) {
    $data = $p['data'] ?? null; $id = $p['id'] ?? null;
    if (!is_string($data) || $data === '' || strlen($data) > 6500000) throw new Fail(400, 'bad_request', 'PDF ontbreekt of is te groot.');
    $name = schoneNaam($p['filename'] ?? null ?: 'Koopovereenkomst.pdf', 'Koopovereenkomst.pdf');
    $r = getOrder($u, $id);
    nietGeannuleerd($r);
    if (empty($r['fields']['fldy7Jq2dzAHhb6rO'])) throw new Fail(400, 'bad_request', 'De order heeft nog geen ordernummer uit Exact.');
    // De vorige koopovereenkomst gaat naar 'Oude versies' in plaats van te verdwijnen
    $vorige = $r['fields']['fldJGMRSo3a1AXQHm'] ?? [];
    $leeg = ['fldJGMRSo3a1AXQHm' => []];
    if ($vorige) {
      $dag = gmdate('Y-m-d');
      $leeg[HIST['oudeVersies']] = array_merge(array_map(fn($a) => ['id' => $a['id']], $r['fields'][HIST['oudeVersies']] ?? []),
        array_map(fn($a) => ['url' => $a['url'], 'filename' => "Vervangen $dag - " . ($a['filename'] ?? '')], $vorige));
    }
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['fields' => $leeg]]);
    uploadNaarAirtable($id, 'fldJGMRSo3a1AXQHm', 'application/pdf', $data, $name, 'PDF uploaden mislukt: ');
    // opnieuw = gewijzigde koopovereenkomst: ook als de klant de eerste al kreeg
    $zetMail = !empty($p['mail']) && !empty($r['fields']['fldvEDw2nDPaMpVWj']) && (!empty($p['opnieuw']) || ($r['fields']['fld3DgCfcj4TUOwyw'] ?? null) !== 'Verstuurd');
    if ($zetMail) at('PATCH', T['ord'] . '/' . $id, ['body' => ['fields' => ['fld3DgCfcj4TUOwyw' => 'Klaar'], 'typecast' => true]]);
    return ['ok' => true, 'mail' => $zetMail];
  },

  // Verkoper vraagt goedkeuring aan voor een concept met een marge onder 35%
  'goedkeuringVragen' => function ($p, $u) {
    $id = $p['id'] ?? null;
    $r = getOrder($u, $id);
    nietGeannuleerd($r);
    if (($r['fields'][O['status']] ?? null) !== 'Concept') throw new Fail(400, 'bad_request', 'Alleen een concept kan goedkeuring krijgen.');
    $reden = mb_substr(trim(jsString($p['reden'] ?? '')), 0, 1000);
    if ($reden === '') throw new Fail(400, 'bad_request', 'Geef een korte reden.');
    $c = margeServer($r['fields'] ?? [], $r['fields'][ORD_OPSLAG] ?? 0);
    $server = ($c['m'] ?? null) !== null ? [MARGE_VELD => rond($c['m']), EUR_VELD => (int)rnd(($c['tot'] - $c['kost']) / 1.21)] : [];
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['typecast' => true, 'fields' => $server + [GK['status'] => 'Aangevraagd', GK['reden'] => $reden, GK['marge'] => null, GK['versie'] => null, GK['door'] => null, GK['op'] => null, GK['reactie'] => null]]]);
    return ['ok' => true];
  },

  // Verkoper vult de code van een manager in (ook als er al een aanvraag in het beheerpaneel wacht)
  'goedkeuringCode' => function ($p, $u) {
    $key = 'gk:' . ($u['id'] ?: ($u['naam'] ?? ''));
    $f = staat(fn($s) => [null, $s['pinFails'][$key] ?? null]);
    if ($f && $f['n'] >= 5 && nuMs() - $f['t'] < 10 * 60000) throw new Fail(429, 'too_many', 'Te vaak een verkeerde code. Probeer het over 10 minuten opnieuw.');
    $id = $p['id'] ?? null;
    $r = getOrder($u, $id);
    nietGeannuleerd($r);
    if (($r['fields'][O['status']] ?? null) !== 'Concept') throw new Fail(400, 'bad_request', 'Alleen een concept kan goedkeuring krijgen.');
    $reden = mb_substr(trim(jsString($p['reden'] ?? '')), 0, 1000);
    if ($reden === '') throw new Fail(400, 'bad_request', 'Geef een korte reden.');
    $door = totpBeheerder(jsString($p['code'] ?? ''));
    if (!$door) {
      $n = ($f && nuMs() - $f['t'] < 10 * 60000 ? $f['n'] : 0) + 1;
      staat(function ($s) use ($key, $n) { $s['pinFails'][$key] = ['n' => $n, 't' => nuMs()]; return [$s, null]; });
      throw new Fail(400, 'bad_request', 'Deze code klopt niet of is al gebruikt. Vraag de manager om de nieuwste code.');
    }
    staat(function ($s) use ($key) { unset($s['pinFails'][$key]); return [$s, null]; });
    $c = margeServer($r['fields'] ?? [], $r['fields'][ORD_OPSLAG] ?? 0);
    $bekend = ($c['m'] ?? null) !== null;
    $m = $r['fields'][MARGE_VELD] ?? null;
    $marge = $bekend ? rond($c['m']) : (is_int($m) || is_float($m) ? $m : 0);
    $server = $bekend ? [MARGE_VELD => $marge, EUR_VELD => (int)rnd(($c['tot'] - $c['kost']) / 1.21)] : [];
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['typecast' => true, 'fields' => $server + [GK['status'] => 'Goedgekeurd', GK['marge'] => $marge, GK['versie'] => gkVersie($r['fields']), GK['door'] => $door . ' (code)', GK['op'] => nuIso(), GK['reden'] => $reden, GK['reactie'] => null, GK_HIST => histRegel($r['fields'][GK_HIST] ?? null, 'Goedgekeurd met code van ' . $door, $r['fields'][MARGE_VELD] ?? null, $reden)]]]);
    return ['ok' => true, 'goedkeuring' => ['status' => 'Goedgekeurd', 'marge' => $marge, 'door' => 'management', 'versie' => gkVersie($r['fields'])]] + ($bekend ? ['servermarge' => $c['m']] : []);
  },

  'adminGoedkeuring' => function ($p, $u) {
    mustAdmin($u);
    $besluit = $p['besluit'] ?? null; $id = $p['id'] ?? null;
    if (!in_array($besluit, ['Goedgekeurd', 'Afgewezen'], true)) throw new Fail(400, 'bad_request', 'Ongeldig besluit.');
    $r = getOrder($u, $id);
    nietGeannuleerd($r);
    $reactie = mb_substr(trim(jsString($p['reactie'] ?? '')), 0, 300);
    $fields = [GK['status'] => $besluit, GK['door'] => $u['naam'], GK['op'] => nuIso(), GK['reactie'] => $reactie !== '' ? $reactie : null];
    if ($besluit === 'Goedgekeurd') $fields[GK['marge']] = isNum($r['fields'][MARGE_VELD] ?? null) ? $r['fields'][MARGE_VELD] : 0;
    $fields[GK['versie']] = $besluit === 'Goedgekeurd' ? gkVersie($r['fields']) : null;
    $fields[GK_HIST] = histRegel($r['fields'][GK_HIST] ?? null, $besluit . ' door ' . $u['naam'], $r['fields'][MARGE_VELD] ?? null, $reactie);
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['typecast' => true, 'fields' => $fields]]);
    return ['ok' => true];
  },

  // Google Authenticator instellen voor de ingelogde beheerder
  'adminTotpStart' => function ($p, $u) {
    mustAdmin($u);
    if (!$u['id']) throw new Fail(400, 'bad_request', 'Log in met je eigen code om de authenticator in te stellen.');
    $secret = b32enc(random_bytes(20));
    at('PATCH', T['vk'] . '/' . $u['id'], ['body' => ['fields' => [VK['totp'] => $secret, VK['totpActief'] => false]]]);
    $label = rawurlencode('De Badkamer Expert:' . $u['naam']);
    return ['secret' => $secret, 'uri' => "otpauth://totp/$label?secret=$secret&issuer=" . rawurlencode('De Badkamer Expert') . '&digits=6&period=30'];
  },
  'adminTotpConfirm' => function ($p, $u) {
    mustAdmin($u);
    if (!$u['id']) throw new Fail(400, 'bad_request', 'Log in met je eigen code.');
    $r = at('GET', T['vk'] . '/' . $u['id'], ['query' => ['returnFieldsByFieldId' => 'true']]);
    if (!totpOk($r['fields'][VK['totp']] ?? null, $p['code'] ?? null)) throw new Fail(400, 'bad_request', 'Deze code klopt niet. Controleer de tijd op je telefoon en probeer de nieuwste code.');
    at('PATCH', T['vk'] . '/' . $u['id'], ['body' => ['fields' => [VK['totpActief'] => true]]]);
    return ['ok' => true];
  },

  'adminResetPin' => function ($p, $u) {
    mustAdmin($u);
    $id = $p['id'] ?? null;
    if (!isRec($id)) throw new Fail(400, 'bad_request', 'Ongeldige verkoper.');
    $rec = at('PATCH', T['vk'] . '/' . $id, ['body' => ['fields' => [VK['pin'] => newPin()], 'returnFieldsByFieldId' => true]]);
    return ['seller' => sellerOut(out($rec))];
  },

  // Bijlage (foto of PDF) bij de order zetten, max. 10 per order
  'uploadBijlage' => function ($p, $u) {
    $types = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    $ct = $p['contentType'] ?? null; $data = $p['data'] ?? null; $id = $p['id'] ?? null;
    if (!in_array($ct, $types, true)) throw new Fail(400, 'bad_request', "Alleen foto's (jpg, png) en PDF.");
    if (!is_string($data) || $data === '' || strlen($data) > 5600000) throw new Fail(400, 'bad_request', 'Bestand ontbreekt of is groter dan 4 MB.');
    $r = getOrder($u, $id);
    if (count($r['fields']['flduds0P4KwjE4i0s'] ?? []) >= 10) throw new Fail(400, 'bad_request', 'Er staan al 10 bijlagen bij deze order.');
    $name = schoneNaam($p['filename'] ?? null ?: 'bijlage', 'bijlage');
    uploadNaarAirtable($id, 'flduds0P4KwjE4i0s', $ct, $data, $name, 'Bijlage uploaden mislukt: ');
    return ['ok' => true];
  },

  // Mijn orders: een verkoper krijgt alleen zijn eigen orders; een beheerder kan "alle" vragen
  'listOrders' => function ($p, $u) {
    $alles = !empty($p['all']) && alleOrders($u);
    // Eigen orders, plus de orders die iemand tijdelijk waarneemt (verlopen waarnemingen vallen weg)
    $filter = $alles ? null : ($u['id'] ? 'OR({Verkoper ID}=' . str($u['id']) . ',{Waarnemer ID}=' . str($u['id']) . ')' : '{Verkoper ID}=""');
    $q = ['pageSize' => 60, 'maxRecords' => 60, 'fields[]' => ORD_READ, 'sort[0][field]' => 'Aangemaakt', 'sort[0][direction]' => 'desc'];
    if ($filter) $q['filterByFormula'] = $filter;
    $records = lijst(T['ord'], $q);
    if (!$alles && $u['id']) $records = array_values(array_filter($records, function ($r) use ($u) {
      $f = (array) $r['cellValuesByFieldId'];
      return ($f[O['verkoperId']] ?? null) === $u['id'] || waarneemt($u, $f);
    }));
    return ['records' => $records];
  },

  // ---------- beheer ----------
  'adminSellers' => function ($p, $u) {
    mustAdmin($u);
    return ['sellers' => array_map('sellerOut', listAll(T['vk'], ['sort[0][field]' => 'Naam']))];
  },

  'adminSaveSeller' => function ($p, $u) {
    mustAdmin($u);
    $id = $p['id'] ?? null;
    $naam = mb_substr(preg_replace('/\s+/u', ' ', trim(jsString($p['naam'] ?? ''))), 0, 60);
    if ($naam === '') throw new Fail(400, 'bad_request', 'Vul een naam in.');
    $rol = in_array($p['rol'] ?? '', ['Beheerder', 'Controleur'], true) ? $p['rol'] : 'Verkoper';
    $email = mb_substr(trim(jsString($p['email'] ?? '')), 0, 120);
    if ($email !== '' && !preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/u', $email)) throw new Fail(400, 'bad_request', 'Ongeldig e-mailadres.');
    $tel = mb_substr(trim(jsString($p['tel'] ?? '')), 0, 40);
    if ($id !== null && !isRec($id)) throw new Fail(400, 'bad_request', 'Ongeldige verkoper.');
    $actief = !empty($p['actief']);
    if ($id && $id === $u['id'] && ($rol !== 'Beheerder' || !$actief)) throw new Fail(400, 'bad_request', 'Je kunt jezelf geen beheerder-af maken of uitschakelen.');
    $zelfdeNaam = lijst(T['vk'], ['filterByFormula' => 'LOWER(TRIM({Naam}))=' . str(mb_strtolower($naam)), 'fields[]' => [VK['naam']]]);
    foreach ($zelfdeNaam as $r) if ($r['id'] !== $id) throw new Fail(400, 'bad_request', 'Er is al een verkoper met deze naam.');
    $pinNodig = array_key_exists('pinNodig', $p) && $p['pinNodig'] !== null ? !empty($p['pinNodig']) : $rol !== 'Beheerder';
    $fields = [VK['naam'] => $naam, VK['rol'] => $rol, VK['actief'] => $actief, VK['email'] => $email !== '' ? $email : null, VK['tel'] => $tel !== '' ? $tel : null, VK['pinNodig'] => $pinNodig];
    if (array_key_exists('opslag', $p) && $p['opslag'] !== null) $fields[VK['opslag']] = opslagVan($p['opslag']);
    $oudeNaam = null;
    if ($id) {
      $old = at('GET', T['vk'] . '/' . $id, ['query' => ['returnFieldsByFieldId' => 'true']]);
      $oudeNaam = ($old['fields'][VK['naam']] ?? null) ?: null;
      $rec = at('PATCH', T['vk'] . '/' . $id, ['body' => ['fields' => $fields, 'typecast' => true, 'returnFieldsByFieldId' => true]]);
    } else {
      $fields[VK['code']] = newCode(); $fields[VK['codeDatum']] = nuIso(); $fields[VK['pin']] = newPin();
      $rec = at('POST', T['vk'], ['body' => ['records' => [['fields' => $fields]], 'typecast' => true, 'returnFieldsByFieldId' => true]])['records'][0];
    }
    wisUserCache();
    // Naam gewijzigd: ook op de bestaande orders van deze verkoper
    $bijgewerkt = 0;
    if ($id && $oudeNaam && $oudeNaam !== $naam) {
      $orders = listAll(T['ord'], ['filterByFormula' => '{Verkoper ID}=' . str($id), 'fields[]' => [O['verkoper']]]);
      foreach (array_chunk($orders, 10) as $chunk) {
        at('PATCH', T['ord'], ['body' => ['records' => array_map(fn($o) => ['id' => $o['id'], 'fields' => [O['verkoper'] => $naam]], $chunk)]]);
      }
      $bijgewerkt = count($orders);
    }
    return ['seller' => sellerOut(out($rec)), 'ordersBijgewerkt' => $bijgewerkt];
  },

  'adminResetCode' => function ($p, $u) {
    mustAdmin($u);
    $id = $p['id'] ?? null;
    if (!isRec($id)) throw new Fail(400, 'bad_request', 'Ongeldige verkoper.');
    $rec = at('PATCH', T['vk'] . '/' . $id, ['body' => ['fields' => [VK['code'] => newCode(), VK['codeDatum'] => nuIso()], 'returnFieldsByFieldId' => true]]);
    wisUserCache();
    return ['seller' => sellerOut(out($rec))];
  },

  // Order tijdelijk aan een andere verkoper geven, of terugnemen ('naar' leeg)
  // Order annuleren met reden, of weer herstellen
  'adminAnnuleren' => function ($p, $u) {
    mustAdmin($u);
    $id = $p['id'] ?? null;
    $r = getOrder($u, $id);
    $f = $r['fields'] ?? [];
    $status = ($f[O['status']] ?? '') ?: 'Concept'; $exact = (string) ($f['fld5HHPPO2QaKZMUn'] ?? ''); $mail = (string) ($f['fld3DgCfcj4TUOwyw'] ?? '');
    $nietVerwerkt = $exact === 'Klaar voor Exact' || $exact === 'Fout';
    if (!empty($p['herstel'])) {
      if ($status !== 'Geannuleerd') throw new Fail(400, 'bad_request', 'Deze order is niet geannuleerd.');
      [$st, $ex] = array_pad(explode('|', (string) ($f[ANN['vorige']] ?? '')), 2, '');
      $velden = [O['status'] => $st === 'Getekend' ? 'Getekend' : 'Concept', ANN['info'] => null, ANN['vorige'] => null];
      // Stond hij nog te wachten op Exact, dan opnieuw aanbieden
      if ($ex === 'Klaar voor Exact' || $ex === 'Fout') $velden['fld5HHPPO2QaKZMUn'] = 'Klaar voor Exact';
      $regel = nlTijd() . ' · ' . $u['naam'] . ': annulering teruggedraaid';
    } else {
      if ($status === 'Geannuleerd') throw new Fail(400, 'bad_request', 'Deze order is al geannuleerd.');
      $waarom = mb_substr(trim(jsString($p['reden'] ?? '')), 0, 500);
      if ($waarom === '') throw new Fail(400, 'bad_request', 'Vul de reden van annuleren in.');
      if ($exact === 'Bezig') throw new Fail(409, 'bad_request', 'Exact is nog bezig met deze order. Probeer het zo opnieuw.');
      $velden = [O['status'] => 'Geannuleerd', ANN['info'] => nlTijd() . ' · ' . $u['naam'] . ': ' . $waarom, ANN['vorige'] => $status . '|' . $exact];
      if ($nietVerwerkt) $velden['fld5HHPPO2QaKZMUn'] = null;
      if ($mail === 'Klaar' || $mail === 'Fout') $velden['fld3DgCfcj4TUOwyw'] = null;
      $regel = nlTijd() . ' · ' . $u['naam'] . ': geannuleerd (' . $waarom . ')';
    }
    $velden[HIST['wijzigingen']] = mb_substr(trim($regel . "\n" . ($f[HIST['wijzigingen']] ?? '')), 0, 90000);
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['typecast' => true, 'fields' => $velden]]);
    return ['ok' => true, 'status' => $velden[O['status']], 'annulering' => $velden[ANN['info']] ?? '', 'exact' => array_key_exists('fld5HHPPO2QaKZMUn', $velden) ? ($velden['fld5HHPPO2QaKZMUn'] ?? '') : $exact];
  },

  'adminOverdragen' => function ($p, $u) {
    mustAdmin($u);
    $id = $p['id'] ?? null;
    $r = getOrder($u, $id);
    $f = $r['fields'] ?? [];
    $naar = $p['naar'] ?? null;
    $wn = ['id' => null, 'naam' => null, 'tot' => null];
    if ($naar) {
      if (!isRec($naar)) throw new Fail(400, 'bad_request', 'Ongeldige verkoper.');
      if ($naar === ($f[O['verkoperId']] ?? null)) throw new Fail(400, 'bad_request', 'Dit is al de verkoper van de order.');
      $gev = lijst(T['vk'], ['filterByFormula' => 'RECORD_ID()=' . str($naar), 'maxRecords' => 1, 'fields[]' => [VK['naam'], VK['actief']]]);
      $v = $gev ? (array) $gev[0]['cellValuesByFieldId'] : [];
      if (empty($v[VK['actief']])) throw new Fail(400, 'bad_request', 'Deze verkoper bestaat niet of is niet actief.');
      $tot = is_string($p['tot'] ?? null) ? $p['tot'] : '';
      if ($tot !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tot) || $tot < vandaag())) throw new Fail(400, 'bad_request', 'Kies een einddatum vanaf vandaag, of laat hem leeg.');
      $wn = ['id' => $naar, 'naam' => (string) ($v[VK['naam']] ?? ''), 'tot' => $tot !== '' ? $tot : null];
    } elseif (empty($f[WN['id']])) throw new Fail(400, 'bad_request', 'Deze order wordt niet waargenomen.');
    $wat = $wn['id'] ? 'tijdelijk overgedragen aan ' . $wn['naam'] . ($wn['tot'] ? ' t/m ' . $wn['tot'] : '') : 'teruggenomen van ' . (($f[WN['naam']] ?? '') ?: 'waarnemer');
    $regel = nlTijd() . ' · ' . $u['naam'] . ': ' . $wat;
    $veld = trim($regel . "\n" . ($f[HIST['wijzigingen']] ?? ''));
    at('PATCH', T['ord'] . '/' . $id, ['body' => ['typecast' => true, 'fields' => [WN['id'] => $wn['id'], WN['naam'] => $wn['naam'], WN['tot'] => $wn['tot'], HIST['wijzigingen'] => mb_substr($veld, 0, 90000)]]]);
    return ['ok' => true, 'waarnemer' => $wn];
  },

  'adminDeleteSeller' => function ($p, $u) {
    mustAdmin($u);
    $id = $p['id'] ?? null;
    if (!isRec($id)) throw new Fail(400, 'bad_request', 'Ongeldige verkoper.');
    if ($id === $u['id']) throw new Fail(400, 'bad_request', 'Je kunt jezelf niet verwijderen.');
    $orders = lijst(T['ord'], ['filterByFormula' => '{Verkoper ID}=' . str($id), 'maxRecords' => 1, 'fields[]' => [O['verkoper']]]);
    if ($orders) throw new Fail(400, 'bad_request', 'Deze verkoper heeft orders. Zet hem op niet actief in plaats van verwijderen.');
    at('DELETE', T['vk'] . '/' . $id);
    wisUserCache();
    return ['ok' => true];
  },

  'adminOrders' => function ($p, $u) {
    mustAdmin($u);
    return ['records' => listAll(T['ord'], ['fields[]' => ORD_ADMIN, 'sort[0][field]' => 'Aangemaakt', 'sort[0][direction]' => 'desc'])];
  },

  // Volledige order (voor het maken van de PDF als die nog niet bij de order staat)
  'adminOrder' => function ($p, $u) {
    mustAdmin($u);
    $r = getOrder($u, $p['id'] ?? null);
    return ['record' => out(['id' => $r['id'], 'createdTime' => $r['createdTime'] ?? null, 'fields' => velden($r, ORD_READ)])];
  },
];

// ---------- verzoek afhandelen ----------
function verwerk(array $ACTIONS): void {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { antwoord(405, ['code' => 'method', 'message' => 'Alleen POST.']); return; }
  if (TOKEN === '' || ACCESS_CODE === '') { antwoord(500, ['code' => 'config', 'message' => 'airtable_token of access_code ontbreekt in config.php.']); return; }
  $ip = $_SERVER['REMOTE_ADDR'] ?? '?';
  $ipKey = hash('sha256', $ip);
  $f = staat(fn($s) => [null, $s['fails'][$ipKey] ?? null]);
  if ($f && $f['n'] >= 15 && nuMs() - $f['t'] < 10 * 60000) { antwoord(429, ['code' => 'too_many', 'message' => 'Te vaak een verkeerde code. Probeer het over 10 minuten opnieuw.']); return; }
  try { $u = whoIs($_SERVER['HTTP_X_ACCESS_CODE'] ?? ''); }
  catch (Fail $e) { antwoord($e->status, ['code' => $e->errCode, 'message' => $e->getMessage()]); return; }
  catch (Throwable $e) { antwoord(503, ['code' => 'server_unavailable', 'message' => 'Airtable is niet bereikbaar.']); return; }
  if (!$u) {
    $n = $f && nuMs() - $f['t'] < 10 * 60000 ? $f['n'] + 1 : 1;
    staat(function ($s) use ($ipKey, $n) { $s['fails'][$ipKey] = ['n' => $n, 't' => nuMs()]; return [$s, null]; });
    usleep(400000);
    antwoord(401, ['code' => 'unauthorized', 'message' => 'Deze code klopt niet of is niet meer actief.']);
    return;
  }
  if ($f) staat(function ($s) use ($ipKey) { unset($s['fails'][$ipKey]); return [$s, null]; });
  $body = json_decode((string)file_get_contents('php://input'), true);
  if (!is_array($body)) { antwoord(400, ['code' => 'bad_request', 'message' => 'Ongeldig verzoek.']); return; }
  $fn = is_string($body['action'] ?? null) ? ($ACTIONS[$body['action']] ?? null) : null;
  if (!$fn) { antwoord(400, ['code' => 'bad_request', 'message' => 'Onbekende actie.']); return; }
  try {
    $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
    antwoord(200, $fn($payload, $u));
  } catch (Fail $e) {
    antwoord($e->status, ['code' => $e->errCode, 'message' => $e->getMessage()] + $e->extra);
  } catch (Throwable $e) {
    error_log('badkamer api: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    antwoord(500, ['code' => 'server_error', 'message' => 'Er ging iets mis op de server.']);
  }
}
verwerk($ACTIONS);
