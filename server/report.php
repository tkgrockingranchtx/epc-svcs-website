<?php
// Daily visitor report for epc-svcs.com. Runs from cron on the hosting account, never from the web.
//   php report.php                    hourly from cron: emails yesterday's report once its log is complete
//   php report.php 2027-01-02         writes that day's PDF only (no email)
//   php report.php 2027-01-02 send    writes and emails it
// The recipient comes from cron's own MAILTO setting (cPanel > Cron Jobs > Cron Email), not from this file.
// Reads the account's own web logs. Saves daily totals only, never IP addresses.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('America/Chicago');
require __DIR__ . '/fpdf/fpdf.php';
const DOMAIN = 'epc-svcs.com';
const SECTIONS = ['services' => 'Services', 'lifecycle' => 'Project lifecycle', 'about' => 'About Tom', 'experience' => 'Project experience', 'contact' => 'Contact'];
$home = getenv('EPC_HOME') ?: (getenv('HOME') ?: dirname(__DIR__, 2));
$out = getenv('EPC_OUT') ?: "$home/epc-report";
foreach (['', '/data', '/pdf', '/sent'] as $d) if (!is_dir($out . $d)) mkdir($out . $d, 0700, true);

$arg = $argv[1] ?? '';
$auto = $arg === '';
if (!$auto && !preg_match('/^\d{4}-\d\d-\d\d$/', $arg)) exit("Bad date\n");
$day = $auto ? date('Y-m-d', strtotime('yesterday')) : $arg;
$hour = (int)date('G');
$to = (string)getenv('MAILTO');
if ($auto && !is_file("$out/welcomed") && filter_var($to, FILTER_VALIDATE_EMAIL)) {   // one test note when a recipient is first set
    $from = 'website@' . DOMAIN;
    $ok = mail($to, 'Test: EPC Services website report', "This is a test. Your daily report for " . DOMAIN . " will come to this address.\r\nIt has a one-page PDF attached and covers the day before. The first one covers December 31, 2026.\r\n",
        "From: EPC Services Website <$from>\r\nContent-Type: text/plain; charset=UTF-8", '-f' . $from);
    if ($ok) file_put_contents("$out/welcomed", date('c'));
    echo date('c') . ($ok ? " test note handed to the mail server\n" : " test note refused by mail()\n");
}
if ($auto && ($hour < 11 || $day < '2026-12-31' || is_file("$out/sent/$day"))) exit(0);   // counting began Dec 31, 2026

$d = count_day($home, $day);
$complete = $d['log_end'] !== null && $d['log_end'] >= strtotime("$day 23:59:59");
if ($auto && !$complete && $hour < 20) exit(0);          // wait for the log; from 8 PM send what there is, and say so
$d['partial'] = !$complete;
file_put_contents("$out/data/$day.json", json_encode($d, JSON_PRETTY_PRINT));
$pdf = "$out/pdf/EPC_Website_Report_$day.pdf";
$say = build_pdf($d, $out, $pdf);
echo date('c') . " $day: {$d['visitors']} visitors, wrote " . basename($pdf) . "\n";
if ($auto || ($argv[2] ?? '') === 'send') {
    if (!send_pdf($day, $say, $pdf)) { echo "NOT SENT: no recipient set, or mail() refused it\n"; exit(1); }
    if ($auto) file_put_contents("$out/sent/$day", date('c'));   // a hand-run test doesn't replace the daily email
    echo "handed to the mail server\n";
}

function count_day(string $home, string $day): array {
    $files = [];
    foreach (["$home/access-logs/*", "$home/logs/*"] as $p) foreach (glob($p) ?: [] as $f) {
        $b = basename($f);
        if (str_starts_with($b, DOMAIN) && !str_contains($b, 'ftp') && !str_contains($b, 'bytes') && is_file($f) && is_readable($f)) $files[] = $f;
    }
    $bot = '/bot|crawl|spider|slurp|preview|facebookexternalhit|meta-external|curl|wget|python|java\/|go-http|headless|monitor|uptime|scan|httpclient|okhttp|axios|node-fetch|lighthouse|semrush|ahrefs/i';
    $re = '/^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+) "([^"]*)" "([^"]*)"/';
    $seen = $view = $beacon = $sec = $click = []; $end = null; $robots = 0;
    foreach ($files as $f) {
        if (!$h = gzopen($f, 'r')) continue;             // gzopen reads plain files too
        while (($line = gzgets($h)) !== false) {
            if (!preg_match($re, $line, $m) || !($t = DateTime::createFromFormat('d/M/Y:H:i:s O', $m[2]))) continue;
            $ts = $t->getTimestamp(); $end = max($end ?? 0, $ts);
            if (date('Y-m-d', $ts) !== $day || isset($seen[$k = md5($line)])) continue;
            $seen[$k] = 1;                               // the same line can sit in both the live log and the archive
            [, $ip, , $method, $url, $status, , $ref, $ua] = $m;
            if ($ua === '-' || $ua === '' || preg_match($bot, $ua)) { $robots++; continue; }
            if ($method !== 'GET' || !in_array($status, ['200', '304'], true)) continue;
            $v = md5("$ip|$ua"); $path = strtok($url, '?');
            if ($path === '/' || $path === '/index.html') {
                $view[$v] ??= ['h' => (int)date('G', $ts), 'ref' => $ref, 'ua' => $ua];
            } elseif ($path === '/e.gif') {
                parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
                $beacon[$v] = 1;
                if (is_string($q['s'] ?? null) && isset(SECTIONS[$q['s']])) $sec[$q['s']][$v] = 1;
                if (in_array($q['c'] ?? null, ['phone', 'email', 'linkedin'], true)) $click[$q['c']][$v] = 1;
            }
        }
        gzclose($h);
    }
    $r = ['date' => $day, 'visitors' => 0, 'hours' => array_fill(0, 24, 0), 'sources' => [], 'devices' => ['Computer' => 0, 'Phone' => 0, 'Tablet' => 0],
          'sections' => [], 'clicks' => [], 'robots' => $robots, 'log_end' => $end];
    foreach ($view as $v => $i) {
        if (!isset($beacon[$v])) { $r['robots']++; continue; }   // a real browser also runs the page's script
        $r['visitors']++; $r['hours'][$i['h']]++;
        $host = preg_replace('/^www\./', '', strtolower((string)parse_url($i['ref'], PHP_URL_HOST)));
        $s = $host === '' || $host === DOMAIN ? 'Typed or bookmark'
           : (preg_match('/linkedin|lnkd\.in/', $host) ? 'LinkedIn'
           : (preg_match('/google|bing|yahoo|duckduckgo|ecosia|brave/', $host) ? 'Search engines' : substr($host, 0, 22)));
        $r['sources'][$s] = ($r['sources'][$s] ?? 0) + 1;
        $dev = preg_match('/iPad|Tablet|SM-T|Kindle|Silk/i', $i['ua']) ? 'Tablet' : (preg_match('/Mobi|iPhone|Android/i', $i['ua']) ? 'Phone' : 'Computer');
        $r['devices'][$dev]++;
    }
    foreach (SECTIONS as $id => $n) $r['sections'][$n] = count(array_intersect_key($sec[$id] ?? [], $view));
    foreach (['phone' => 'Phone number', 'email' => 'Email address', 'linkedin' => 'LinkedIn profile'] as $id => $n) $r['clicks'][$n] = count($click[$id] ?? []);
    arsort($r['sources']);
    return $r;
}

function load_day(string $out, string $day): ?array {
    $f = "$out/data/$day.json";
    return is_file($f) ? json_decode(file_get_contents($f), true) : null;
}

function build_pdf(array $d, string $out, string $file): string {
    $V = $d['visitors']; $C = array_sum($d['clicks']);
    $s = fn($n) => $n === 1 ? '' : 's'; $pc = fn($n) => $V ? round(100 * $n / $V) . '%' : '0%';
    $say = 'No visitors were counted.';
    if ($V) {
        $h = array_search(max($d['hours']), $d['hours']); $from = array_key_first($d['sources']);
        $from = ['Typed or bookmark' => 'people typing the address or using a bookmark', 'Search engines' => 'search engines'][$from] ?? $from;
        $say = "$V visitor{$s($V)}, most often from $from. Busiest around " . (($h % 12) ?: 12) . ($h < 12 ? ' AM' : ' PM') . '. '
             . ($C ? "$C click{$s($C)} on your phone, email or LinkedIn." : 'Nobody clicked your phone, email or LinkedIn.');
    }
    if ($d['partial']) $say .= $d['log_end'] ? ' The web log only ran through ' . date('g:i A, M j', $d['log_end']) . ', so this may be low.' : ' The web log could not be found, so this is not a real count.';
    $trend = []; $mv = $mc = 0;
    for ($i = 13; $i >= 0; $i--) { $x = date('Y-m-d', strtotime("{$d['date']} -$i days")); $trend[date('n/j', strtotime($x))] = load_day($out, $x)['visitors'] ?? null; }
    foreach (glob("$out/data/" . substr($d['date'], 0, 7) . '-*.json') as $f) {
        $x = json_decode(file_get_contents($f), true);
        if ($x['date'] <= $d['date']) { $mv += $x['visitors']; $mc += array_sum($x['clicks']); }
    }
    $prev = load_day($out, date('Y-m-d', strtotime("{$d['date']} -1 day")));
    $vs = !$prev ? 'no count the day before' : ($V === $prev['visitors'] ? 'same as day before' : abs($V - $prev['visitors']) . ($V > $prev['visitors'] ? ' more' : ' fewer') . ' than day before');

    $p = new FPDF('P', 'pt', 'Letter'); $p->SetAutoPageBreak(false); $p->AddPage(); $L = 36; $W = 540;
    $ink = [27, 36, 19]; $mute = [85, 99, 90]; $green = [31, 92, 52]; $pale = [169, 196, 177];
    $t = function ($x, $y, $txt, $size = 9.5, $b = '', $c = null, $al = 'L', $w = 0) use ($p, $ink) {
        $p->SetFont('Helvetica', $b, $size); $p->SetTextColor(...($c ?? $ink)); $p->SetXY($x, $y);
        $p->Cell($w, $size * 1.3, iconv('UTF-8', 'windows-1252//TRANSLIT', (string)$txt), 0, 0, $al);
    };
    $box = function ($x, $y, $w, $h, $title, $note = '') use ($p, $t, $mute) {
        $p->SetDrawColor(211, 219, 214); $p->SetLineWidth(.8); $p->Rect($x, $y, $w, $h); $t($x + 11, $y + 9, $title, 10.5, 'B');
        if ($note) $t($x + 11, $y + 10, $note, 8.5, '', $mute, 'R', $w - 22);
    };
    $rows = function ($x, $y, $w, $items) use ($p, $t, $green, $mute) {
        $items = array_filter($items);
        if (!$items) { $t($x + 11, $y + 30, 'None', 9.5, '', $mute); return; }
        $mx = max($items); $i = 0;
        foreach (array_slice($items, 0, 5, true) as $k => $v) {
            $yy = $y + 29 + 17 * $i++; $t($x + 11, $yy, $k, 9); $p->SetFillColor(...$green);
            $p->Rect($x + 118, $yy + 2, max(3, ($w - 160) * $v / $mx), 8, 'F'); $t($x + $w - 41, $yy, $v, 9, 'B', null, 'R', 30);
        }
    };
    $cols = function ($x, $y, $w, $h, $vals, $lab, $hi, $all) use ($p, $t, $green, $pale, $mute) {
        $mx = max(1, max(array_map('intval', $vals))); $st = $w / count($vals); $bw = min(20, $st - 3);
        foreach ($vals as $i => $v) {
            $bx = $x + $i * $st + ($st - $bw) / 2;
            if ($v) {
                $bh = max(3, ($h - 12) * $v / $mx); $p->SetFillColor(...($hi === null || $hi === $i ? $green : $pale));
                $p->Rect($bx, $y + $h - $bh, $bw, $bh, 'F');
                if ($all || $v == $mx) $t($bx - 8, $y + $h - $bh - 11, $v, 7.5, 'B', null, 'C', $bw + 16);
            } elseif ($v === 0 && $all) $t($bx - 8, $y + $h - 11, '0', 7.5, '', $mute, 'C', $bw + 16);
            $t($bx - 10, $y + $h + 3, $lab[$i], 7.5, '', $mute, 'C', $bw + 20);
        }
        $p->SetDrawColor(195, 204, 198); $p->Line($x, $y + $h, $x + $w, $y + $h);
    };

    $p->SetFillColor(...$green); $p->Rect(0, 0, 612, 7, 'F');
    $logo = __DIR__ . '/../logo.png'; if (is_file($logo)) $p->Image($logo, $L, 22, 0, 42);
    $t($L + 112, 26, 'Daily website report', 19, 'B'); $t($L + 112, 51, DOMAIN, 9.5, '', $mute);
    $t($L, 28, date('l, F j, Y', strtotime($d['date'])), 10, 'B', null, 'R', $W);
    $t($L, 44, "Month to date: $mv visitor{$s($mv)}, $mc contact click{$s($mc)}", 9, '', $mute, 'R', $W);
    $p->SetFillColor(15, 40, 25); $p->Rect($L, 76, $W, 44, 'F'); $p->SetFont('Helvetica', '', 11); $p->SetTextColor(238, 244, 239);
    $p->SetXY($L + 11, $p->GetStringWidth($say) > $W - 28 ? 82 : 90); $p->MultiCell($W - 22, 15.5, $say, 0, 'L');
    $li = $d['sources']['LinkedIn'] ?? 0; $ph = $d['devices']['Phone']; $x = $L;
    foreach ([['Visitors', $V, $vs], ['Contact clicks', $C, 'phone, email, LinkedIn'], ['From LinkedIn', $li, $pc($li) . ' of visitors'], ['On a phone', $pc($ph), "$ph of $V"]] as [$a, $b, $c]) {
        $p->SetDrawColor(211, 219, 214); $p->Rect($x, 130, 127.5, 66);
        $t($x + 11, 137, $a, 9, '', $mute); $t($x + 11, 150, $b, 21, 'B'); $t($x + 11, 178, $c, 8.5, '', $mute); $x += 137.5;
    }
    $box($L, 206, $W, 118, 'Visitors, last 14 days'); $cols($L + 11, 232, $W - 22, 72, array_values($trend), array_keys($trend), 13, true);
    $w = 265; $R = $L + 275;
    $box($L, 334, $w, 122, 'What they looked at', 'visitors who scrolled to it'); $rows($L, 334, $w, $d['sections']);
    $box($R, 334, $w, 122, 'Where they came from', 'visitors'); $rows($R, 334, $w, $d['sources']);
    $box($L, 466, $w, 88, 'How they reached out', 'visitors who clicked'); $rows($L, 466, $w, $d['clicks']);
    $box($R, 466, $w, 88, 'Device', 'visitors'); $rows($R, 466, $w, $d['devices']);
    $hl = array_map(fn($i) => $i % 3 ? '' : (($i % 12) ?: 12) . ($i < 12 ? 'a' : 'p'), range(0, 23));
    $box($L, 564, $W, 104, 'Busy hours', 'visitors by hour, Central time'); $cols($L + 11, 592, $W - 22, 56, $d['hours'], $hl, null, false);
    $t($L, 736, 'Known robots are left out. A contact click means someone tapped the link, not that they called or wrote.', 8, '', $mute);
    $t($L, 748, 'A visitor is one device in one day. Your own visits count too.', 8, '', $mute);
    $p->SetTitle("EPC Services website report {$d['date']}"); $p->Output('F', $file);
    return $say;
}

function send_pdf(string $day, string $say, string $file): bool {
    $to = (string)getenv('MAILTO');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $from = 'website@' . DOMAIN; $b = 'epc' . bin2hex(random_bytes(12)); $n = basename($file); $nice = date('l, F j', strtotime($day));
    $h = "From: EPC Services Website <$from>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$b\"";
    $m = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nEPC Services website, $nice\r\n\r\n$say\r\n\r\nThe one-page report is attached.\r\n\r\nhttps://" . DOMAIN . "\r\n"
       . "--$b\r\nContent-Type: application/pdf; name=\"$n\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$n\"\r\n\r\n"
       . chunk_split(base64_encode(file_get_contents($file))) . "--$b--\r\n";
    return mail($to, "EPC Services website report: $nice", $m, $h, '-f' . $from);
}
