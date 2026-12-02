<?php
// drive_upload.php — upload a PDF to a Google Drive folder as a service account.
// No Google client library — just a hand-rolled JWT (RS256, signed with the
// service account's private key) exchanged for an OAuth2 access token.

function drive_get_access_token(string $scope = 'https://www.googleapis.com/auth/drive.file'): string {
    $keyPath = GOOGLE_SERVICE_ACCOUNT_KEY_PATH;
    $key = json_decode(file_get_contents($keyPath), true);
    if (!$key || empty($key['private_key']) || empty($key['client_email'])) {
        throw new RuntimeException('Invalid service account key file at ' . $keyPath);
    }

    $now = time();
    $header = ['alg' => 'RS256', 'typ' => 'JWT'];
    $claims = [
        'iss'   => $key['client_email'],
        'scope' => $scope,
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ];
    $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $signingInput = $b64(json_encode($header)) . '.' . $b64(json_encode($claims));

    $signature = '';
    $ok = openssl_sign($signingInput, $signature, $key['private_key'], 'SHA256');
    if (!$ok) throw new RuntimeException('Failed to sign JWT with service account key');
    $jwt = $signingInput . '.' . $b64($signature);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode((string)$resp, true);
    if ($status !== 200 || empty($data['access_token'])) {
        throw new RuntimeException('Google token exchange failed: ' . $resp);
    }
    return $data['access_token'];
}

// Uploads $localPdfPath into $folderId, named $filename.
// Returns ['id' => ..., 'webViewLink' => ...].
function drive_upload_pdf(string $localPdfPath, string $filename, string $folderId): array {
    $accessToken = drive_get_access_token();

    $metadata = json_encode(['name' => $filename, 'parents' => [$folderId]]);
    $boundary = 'cvdrive' . bin2hex(random_bytes(8));
    $pdfData = file_get_contents($localPdfPath);
    if ($pdfData === false) throw new RuntimeException('Could not read generated PDF at ' . $localPdfPath);

    $body = "--$boundary\r\n"
        . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
        . $metadata . "\r\n"
        . "--$boundary\r\n"
        . "Content-Type: application/pdf\r\n\r\n"
        . $pdfData . "\r\n"
        . "--$boundary--";

    $url = 'https://www.googleapis.com/upload/drive/v3/files'
        . '?uploadType=multipart&supportsAllDrives=true&fields=id,webViewLink';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: multipart/related; boundary=' . $boundary,
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode((string)$resp, true);
    if ($status !== 200 || empty($data['id'])) {
        throw new RuntimeException('Drive upload failed: ' . $resp);
    }
    return $data;
}

// Thrown when an update targets a file id that no longer exists in Drive
// (deleted/moved out from under us) — callers should fall back to a fresh upload.
class DriveFileNotFoundException extends RuntimeException {}

// Overwrites an existing Drive file's content and name in place (same file id,
// same webViewLink) so re-saving a contract doesn't pile up duplicate files.
// Returns ['id' => ..., 'webViewLink' => ...].
function drive_update_pdf(string $fileId, string $localPdfPath, string $filename): array {
    $accessToken = drive_get_access_token();

    $metadata = json_encode(['name' => $filename]);
    $boundary = 'cvdrive' . bin2hex(random_bytes(8));
    $pdfData = file_get_contents($localPdfPath);
    if ($pdfData === false) throw new RuntimeException('Could not read generated PDF at ' . $localPdfPath);

    $body = "--$boundary\r\n"
        . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
        . $metadata . "\r\n"
        . "--$boundary\r\n"
        . "Content-Type: application/pdf\r\n\r\n"
        . $pdfData . "\r\n"
        . "--$boundary--";

    $url = 'https://www.googleapis.com/upload/drive/v3/files/' . rawurlencode($fileId)
        . '?uploadType=multipart&supportsAllDrives=true&fields=id,webViewLink';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PATCH',
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: multipart/related; boundary=' . $boundary,
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status === 404) {
        throw new DriveFileNotFoundException('Drive file not found: ' . $fileId);
    }

    $data = json_decode((string)$resp, true);
    if ($status !== 200 || empty($data['id'])) {
        throw new RuntimeException('Drive update failed: ' . $resp);
    }
    return $data;
}

// Creates a new Google Doc in the folder from HTML. Drive converts the HTML on upload,
// so the result is a normal editable Doc. Returns ['id' => ..., 'webViewLink' => ...].
function drive_create_google_doc(string $html, string $name, string $folderId): array {
    $accessToken = drive_get_access_token();

    $metadata = json_encode(['name' => $name, 'parents' => [$folderId], 'mimeType' => 'application/vnd.google-apps.document']);
    $boundary = 'cvdrive' . bin2hex(random_bytes(8));
    $body = "--$boundary\r\n"
        . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
        . $metadata . "\r\n"
        . "--$boundary\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
        . $html . "\r\n"
        . "--$boundary--";

    $url = 'https://www.googleapis.com/upload/drive/v3/files'
        . '?uploadType=multipart&supportsAllDrives=true&fields=id,webViewLink';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: multipart/related; boundary=' . $boundary,
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
    ]);
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode((string)$resp, true);
    if ($status !== 200 || empty($data['id'])) {
        throw new RuntimeException('Google Doc creation failed: ' . $resp);
    }
    return $data;
}

// Google Docs ignores print-only CSS, so the on-screen look (grey page, floating toolbar,
// loose line spacing) would import as-is. This applies the print rules unconditionally,
// drops the toolbar and scripts, and swaps fonts Docs does not have.
function drive_prepare_html_for_docs(string $html): string {
    $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);
    $html = preg_replace('#<div class="toolbar">.*?</div>\s*#is', '', $html, 1);

    // Pull the @media print block out of its wrapper and append its rules so they always apply.
    $pos = stripos($html, '@media print');
    if ($pos !== false) {
        $open = strpos($html, '{', $pos);
        if ($open !== false) {
            $depth = 0; $end = null;
            for ($i = $open, $n = strlen($html); $i < $n; $i++) {
                if ($html[$i] === '{') $depth++;
                elseif ($html[$i] === '}') { $depth--; if ($depth === 0) { $end = $i; break; } }
            }
            if ($end !== null) {
                $inner = substr($html, $open + 1, $end - $open - 1);
                $html = substr($html, 0, $pos) . substr($html, $end + 1);
                $html = preg_replace('#</style>#i', $inner . "\n</style>", $html, 1);
            }
        }
    }
    // One plain font throughout (Docs substitutes unknown fonts unpredictably), and no grey page colour.
    $html = preg_replace("/'Segoe UI'\s*,\s*sans-serif/i", 'Arial, Helvetica, sans-serif', $html);
    $html = preg_replace("/'Georgia'\s*,\s*(?:'Times New Roman'\s*,\s*)?serif/i", 'Arial, Helvetica, sans-serif', $html);
    $html = preg_replace('/background:\s*#f0f2f5/i', 'background: #fff', $html);
    // Grey and slate text (section labels, "Private & Confidential", notes) reads better as plain black in a Doc.
    $html = preg_replace('/color:\s*#(?:9ca3af|6b7280|5a5a7a|4a4a6a|3a3a5e|2a2a3e)\b/i', 'color: #000000', $html);
    $html = preg_replace('/line-height:\s*1\.[5-9]\d*/i', 'line-height: 1.45', $html);
    // Nothing smaller than 11pt: the on-screen sizes (about 10pt body, 9pt notes) are too small in a Doc.
    $html = preg_replace_callback('/font-size\s*:\s*([0-9.]+)\s*(rem|em|px|pt)/i', function ($m) {
        $v = (float)$m[1];
        switch (strtolower($m[2])) {
            case 'pt':  $pt = $v; break;
            case 'px':  $pt = $v * 0.75; break;
            case 'rem': $pt = $v * 12; break;
            default:    $pt = $v * 11;   // em, relative to the 11pt body
        }
        return 'font-size: ' . max(11.0, round($pt * 2) / 2) . 'pt';
    }, $html);
    $html = drive_signature_tables_for_docs($html);
    // Doc-only layout: no box/padding around the parties, a compact bank-details table.
    $docCss = "\n.con-party-block { background: none; border: none; padding: 0; margin: 0 0 6pt; }\n"
        . ".bank-table td { padding: 2pt 6pt; line-height: 1.15; }\n"
        . ".bank-table .bank-subhead td { padding: 2pt 6pt; }\n";
    $html = preg_replace('#</style>#i', $docCss . '</style>', $html, 1);
    return $html;
}

// ─── Page breaks and real legal numbering (needs the Google Docs API) ──────────────────────
// Docs ignores page-break CSS and cannot build "1. / 1.1. / 1.1.1." lists from HTML, so the
// HTML is marked with short tokens and drive_docs_apply_structure() swaps them for real page
// breaks and a real multilevel numbered list through the Docs API after the Doc exists.
const DOCS_TOKEN_PAGEBREAK = "\u{00A7}\u{00A7}PB\u{00A7}\u{00A7}";
function docs_list_token(int $level): string { return "\u{00A7}L{$level}\u{00A7}"; }   // level 1..3

function drive_mark_structure_for_docs(string $html): string {
    $t1 = docs_list_token(1); $t2 = docs_list_token(2); $t3 = docs_list_token(3);

    // The Annexure heading's top rule is not needed once it starts its own page.
    $html = preg_replace('#(\.ann-header\s*\{[^}]*?)border-top:[^;]*;#', '$1', $html);
    // ...and neither are its big on-screen margins (they showed up as a blank gap or an extra empty page).
    $html = preg_replace('#(\.ann-header\s*\{[^}]*?)padding:[^;]*;#', '$1padding: 0 0 12px;', $html);
    $html = preg_replace('#(\.ann-header\s*\{[^}]*?)margin:[^;]*;#', '$1margin: 0 0 16px;', $html);
    // Every Annexure starts on a new page.
    $html = preg_replace('#<div class="ann-header">#', '<p>' . DOCS_TOKEN_PAGEBREAK . '</p><div class="ann-header">', $html);

    // Main clauses: drop the typed numbers, mark the level instead.
    $levels = ['head' => $t1, 'sub' => $t2, 'sub2' => $t3];
    $html = preg_replace_callback('#(<p class="cl-(head|sub|sub2)">)<span class="cl-num">[^<]*</span>(?:&nbsp;|\s)*#', function ($m) use ($levels) {
        return $m[1] . $levels[$m[2]];
    }, $html);
    // The Docs list supplies its own indent.
    $html = preg_replace('#(\.cl-sub2?\s*\{[^}]*?)padding-left:\s*\d+px;?#', '$1', $html);

    // "Whereas" items.
    $html = preg_replace_callback('#(<div class="con-section-head">Whereas</div>)(.*?)(<!-- Points of Agreement -->)#s', function ($m) use ($t1) {
        return $m[1] . preg_replace('#(<p[^>]*>)\s*\d+\.(?:&nbsp;|\s)+#', '$1' . $t1, $m[2]) . $m[3];
    }, $html);

    // NDA sections: number typed inside the bold lead-in.
    $html = preg_replace('#(<div class="nda-section">\s*)<span class="nda-num">\d+\.(?:&nbsp;|\s)*#', '$1' . $t1 . '<span class="nda-num">', $html);

    return $html;
}

// Pure planning step (so it can be tested without Google): from the Doc's paragraphs, work out
// the batchUpdate requests. $paras = list of ['s' => start, 'e' => end, 'text' => text, 'p' => bool].
// Requests are ordered from the end of the document backwards so indexes stay valid.
function drive_docs_plan_requests(array $paras): array {
    $pb = DOCS_TOKEN_PAGEBREAK;
    $ops = [];          // each: ['start' => int, 'requests' => [...]]
    $run = null; $pendingEmpty = [];
    $flush = function () use (&$run, &$pendingEmpty, &$ops) {
        if ($run) {
            $reqs = [];
            $tail = $run[count($run) - 1]['e'];
            $delta = 0;
            foreach (array_reverse($run) as $en) {
                if ($en['kind'] === 'empty') {
                    $reqs[] = ['deleteContentRange' => ['range' => ['startIndex' => $en['s'], 'endIndex' => $en['e']]]];
                    $delta -= ($en['e'] - $en['s']);
                } else {
                    $at = $en['s'] + $en['off'];
                    $reqs[] = ['deleteContentRange' => ['range' => ['startIndex' => $at, 'endIndex' => $at + 4]]];
                    $delta -= 4;
                    if ($en['level'] > 1) {
                        $reqs[] = ['insertText' => ['location' => ['index' => $at], 'text' => str_repeat("\t", $en['level'] - 1)]];
                        $delta += $en['level'] - 1;
                    }
                }
            }
            $reqs[] = ['createParagraphBullets' => [
                'range' => ['startIndex' => $run[0]['s'], 'endIndex' => $tail + $delta],
                'bulletPreset' => 'NUMBERED_DECIMAL_NESTED',
            ]];
            $ops[] = ['start' => $run[0]['s'], 'requests' => $reqs];
        }
        $run = null; $pendingEmpty = [];
    };
    for ($i = 0, $cnt = count($paras); $i < $cnt; $i++) {
        $p = $paras[$i];
        if (empty($p['p'])) { $flush(); continue; }
        $text = $p['text'];
        $trim = trim($text);
        if ($trim === $pb) {
            $flush();
            // The marker (and any blank paragraphs after it) is removed and the next real line, the
            // Annexure label, is set to start a new page. A break character would leave a blank page
            // whenever the content before it ends at the bottom of a page.
            $j = $i + 1;
            while ($j < $cnt && !empty($paras[$j]['p']) && trim($paras[$j]['text']) === '') $j++;
            if ($j < $cnt && !empty($paras[$j]['p'])) {
                $t = $paras[$j];
                $ops[] = ['start' => $p['s'], 'requests' => [
                    ['updateParagraphStyle' => ['range' => ['startIndex' => $t['s'], 'endIndex' => $t['e']],
                        'paragraphStyle' => ['pageBreakBefore' => true], 'fields' => 'pageBreakBefore']],
                    ['deleteContentRange' => ['range' => ['startIndex' => $p['s'], 'endIndex' => $t['s']]]],
                ]];
                $i = $j - 1;
            }
        } elseif (preg_match('/^(\s*)\x{00A7}L([123])\x{00A7}/u', $text, $m)) {
            if ($run === null) { $run = []; }
            else { foreach ($pendingEmpty as $e) $run[] = $e; }
            $pendingEmpty = [];
            $run[] = ['kind' => 'item', 's' => $p['s'], 'e' => $p['e'], 'off' => mb_strlen($m[1], 'UTF-8'), 'level' => (int)$m[2]];
        } elseif ($trim === '') {
            if ($run !== null) $pendingEmpty[] = ['kind' => 'empty', 's' => $p['s'], 'e' => $p['e']];
        } else {
            $flush();
        }
    }
    $flush();
    usort($ops, fn($a, $b) => $b['start'] <=> $a['start']);
    $requests = [];
    foreach ($ops as $op) foreach ($op['requests'] as $r) $requests[] = $r;
    return $requests;
}

function drive_docs_call(string $method, string $url, ?array $body, string $token): array {
    $ch = curl_init($url);
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
             CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json']];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode((string)$resp, true);
    if ($status < 200 || $status >= 300) {
        $msg = $data['error']['message'] ?? substr((string)$resp, 0, 200);
        throw new RuntimeException('Docs API ' . $status . ': ' . $msg);
    }
    return $data ?: [];
}

// Turns the tokens in a freshly created Doc into page breaks and a real "1. / 1.1. / 1.1.1." list.
// Never throws: returns ['ok' => bool, 'error' => ?string]. The Doc is already usable if this fails.
function drive_docs_apply_structure(string $docId): array {
    try {
        $tok = drive_get_access_token('https://www.googleapis.com/auth/documents https://www.googleapis.com/auth/drive.file');
        $base = 'https://docs.googleapis.com/v1/documents/' . rawurlencode($docId);
        $doc = drive_docs_call('GET', $base, null, $tok);
        $paras = [];
        foreach (($doc['body']['content'] ?? []) as $el) {
            if (!isset($el['paragraph'])) { $paras[] = ['p' => false]; continue; }
            $text = '';
            foreach (($el['paragraph']['elements'] ?? []) as $pe) $text .= $pe['textRun']['content'] ?? '';
            $paras[] = ['p' => true, 's' => (int)($el['startIndex'] ?? 0), 'e' => (int)$el['endIndex'], 'text' => $text];
        }
        $requests = drive_docs_plan_requests($paras);
        if ($requests) drive_docs_call('POST', $base . ':batchUpdate', ['requests' => $requests], $tok);

        // Second pass on the Doc as it now stands: spacing and stray blank paragraphs.
        $doc2 = drive_docs_call('GET', $base, null, $tok);
        $paras2 = [];
        foreach (($doc2['body']['content'] ?? []) as $el) {
            if (isset($el['table'])) {
                $first = '';
                foreach (($el['table']['tableRows'][0]['tableCells'][0]['content'] ?? []) as $c) {
                    foreach (($c['paragraph']['elements'] ?? []) as $pe) $first .= $pe['textRun']['content'] ?? '';
                }
                $row0 = [];
                foreach (($el['table']['tableRows'][0]['tableCells'] ?? []) as $cell) {
                    foreach (($cell['content'] ?? []) as $c) {
                        if (isset($c['paragraph'])) $row0[] = [(int)$c['startIndex'], (int)$c['endIndex']];
                    }
                }
                $paras2[] = ['p' => false, 'table' => true, 'row0' => $row0, 's' => (int)($el['startIndex'] ?? 0), 'rows' => count($el['table']['tableRows']),
                             'cols' => (int)($el['table']['columns'] ?? 0),
                             'first' => preg_replace('/[\s\x{00A0}]+/u', '', $first)];   // blank even if it holds only a non-breaking space
                continue;
            }
            if (!isset($el['paragraph'])) { $paras2[] = ['p' => false]; continue; }
            $text = '';
            foreach (($el['paragraph']['elements'] ?? []) as $pe) $text .= $pe['textRun']['content'] ?? '';
            $paras2[] = ['p' => true, 's' => (int)($el['startIndex'] ?? 0), 'e' => (int)$el['endIndex'], 'text' => $text,
                         'list' => $el['paragraph']['bullet']['listId'] ?? null, 'level' => (int)($el['paragraph']['bullet']['nestingLevel'] ?? 0)];
        }
        $spacing = drive_docs_plan_spacing($paras2);
        if ($spacing) drive_docs_call('POST', $base . ':batchUpdate', ['requests' => $spacing], $tok);
        return ['ok' => true, 'error' => null, 'requests' => count($requests) + count($spacing)];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// null when the Google Docs API can be used; otherwise a short reason. Checked before the HTML is
// marked, so a project without the API switched on still gets a clean Doc (with typed numbers).
function drive_docs_api_unavailable_reason(): ?string {
    try {
        $tok = drive_get_access_token('https://www.googleapis.com/auth/documents https://www.googleapis.com/auth/drive.file');
        $ch = curl_init('https://docs.googleapis.com/v1/documents/cv-availability-check?fields=title');
        curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status === 404 || $status === 400) return null;       // API answered: that document simply does not exist
        $data = json_decode((string)$resp, true);
        $msg = $data['error']['message'] ?? ('HTTP ' . $status);
        if (stripos($msg, 'has not been used') !== false || stripos($msg, 'disabled') !== false) return 'The Google Docs API is not enabled for this Google project yet';
        return $msg;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

// Each signature block (two columns of name / title / company / email) becomes a 2 x 2 table:
// the top row is left blank and tall enough to sign in, the bottom row holds the names.
function drive_signature_tables_for_docs(string $html): string {
    $out = ''; $pos = 0;
    while (($i = strpos($html, '<div class="sig-grid">', $pos)) !== false) {
        $out .= substr($html, $pos, $i - $pos);
        $rest = substr($html, $i);
        $end = null; $depth = 0;
        if (preg_match_all('#</?div\b[^>]*>#', $rest, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $t) {
                if ($t[0][1] !== '/') { $depth++; }
                else { $depth--; if ($depth === 0) { $end = $t[1] + strlen($t[0]); break; } }
            }
        }
        if ($end === null) { $out .= substr($html, $i); $pos = strlen($html); break; }
        $block = substr($rest, 0, $end);
        $cols = []; $cur = -1;
        if (preg_match_all('#<div class="sig-(space|name|detail)">(.*?)</div>#s', $block, $tok, PREG_SET_ORDER)) {
            foreach ($tok as $t) {
                if ($t[1] === 'space') { $cols[] = []; $cur++; continue; }
                if ($cur < 0) { $cols[] = []; $cur = 0; }
                $cols[$cur][] = [$t[1], $t[2]];
            }
        }
        while (count($cols) < 2) $cols[] = [];
        $cell = function (array $lines): string {
            if (!$lines) return '<p style="margin:0">&nbsp;</p>';
            $s = '';
            foreach ($lines as [$kind, $txt]) {
                $s .= $kind === 'name' ? '<p style="margin:0"><strong>' . $txt . '</strong></p>' : '<p style="margin:0">' . $txt . '</p>';
            }
            return $s;
        };
        $b = 'border:1px solid #888888;';
        $out .= '<table style="width:100%;border-collapse:collapse;"><tr>'
            . '<td style="width:50%;height:78pt;' . $b . '">&nbsp;</td><td style="width:50%;height:78pt;' . $b . '">&nbsp;</td></tr>'
            . '<tr><td style="' . $b . 'padding:5pt 8pt;vertical-align:top;">' . $cell($cols[0]) . '</td>'
            . '<td style="' . $b . 'padding:5pt 8pt;vertical-align:top;">' . $cell($cols[1]) . '</td></tr></table>';
        $pos = $i + $end;
    }
    return $out . substr($html, $pos);
}

// Pure planning step for the spacing pass: from the Doc's paragraphs, work out the requests that
// remove stray blank paragraphs and set space before/after the headings that need it. Highest
// index first so earlier requests never move later ones.
function drive_docs_plan_spacing(array $paras): array {
    // text => [space above pt (null = leave), space below pt (null = leave), delete the blank paragraph after it]
    $exact = [
        'Parties'                                                 => [null, 0, true],
        'Whereas'                                                 => [24, 0, true],
        'Points of agreement'                                     => [24, 6, false],
        'The agreement is electronically executed. Signatories:' => [24, null, false],
        'Scope of Work'                                           => [null, 12, false],
        'Fee & Terms of Payment'                                  => [null, 12, false],
        'Mutual Non-Disclosure Agreement'                         => [null, 12, false],
        'Objective:'                                              => [null, 0, true],
        'Activities / Services:'                                  => [14, null, false],
    ];
    $prefix = [   // paragraph starts with this text
        'The Client is keen to hire the services of the Consultant.' => [null, 0, true],
    ];
    $ops = [];
    $n = count($paras);

    // Headings shown in bold.
    $boldTexts = ['Parties', 'Whereas', 'Points of agreement', 'Scope of Work', 'Fee & Terms of Payment',
                  'Mutual Non-Disclosure Agreement', 'Marketing Services Agreement'];
    foreach ($paras as $p) {
        if (!empty($p['p']) && in_array(trim($p['text']), $boldTexts, true)) {
            $ops[] = ['start' => $p['s'], 'req' => ['updateTextStyle' => [
                'range' => ['startIndex' => $p['s'], 'endIndex' => $p['e'] - 1], 'textStyle' => ['bold' => true], 'fields' => 'bold']]];
            // Keep a heading on the same page as the text under it.
            $ops[] = ['start' => $p['s'], 'req' => ['updateParagraphStyle' => [
                'range' => ['startIndex' => $p['s'], 'endIndex' => $p['e']], 'paragraphStyle' => ['keepWithNext' => true], 'fields' => 'keepWithNext']]];
        }
    }

    // The line above a signature table stays with the table.
    $keepWithTable = ['Agreed and accepted:', 'The agreement is electronically executed. Signatories:'];
    foreach ($paras as $p) {
        if (!empty($p['p']) && in_array(trim($p['text']), $keepWithTable, true)) {
            $ops[] = ['start' => $p['s'], 'req' => ['updateParagraphStyle' => [
                'range' => ['startIndex' => $p['s'], 'endIndex' => $p['e']], 'paragraphStyle' => ['keepWithNext' => true], 'fields' => 'keepWithNext']]];
        }
    }

    // Blank paragraphs at the very top of the Doc (before the first line of text) go. The Doc starts with a
    // section break, which is not a paragraph and is skipped.
    $firstPara = null; $firstText = null;
    foreach ($paras as $i => $p) {
        if (empty($p['p'])) { if ($firstPara === null) continue; break; }
        if ($firstPara === null) $firstPara = $i;
        if (trim($p['text']) !== '') { $firstText = $i; break; }
    }
    if ($firstPara !== null && $firstText !== null && $firstText > $firstPara) {
        $ops[] = ['start' => $paras[$firstPara]['s'], 'req' => ['deleteContentRange' => ['range' => [
            'startIndex' => $paras[$firstPara]['s'], 'endIndex' => $paras[$firstText]['s']]]]];
    }

    // Main clause numbers (1, 2, 3 ...) get 10pt of space above them; sub-levels (1.1, 1.2) do not. Only lists that
    // have sub-levels count, and the very first main number keeps no extra space.
    $listLevels = [];
    foreach ($paras as $p) { if (!empty($p['p']) && !empty($p['list'])) $listLevels[$p['list']] = max($listLevels[$p['list']] ?? 0, $p['level'] ?? 0); }
    $seenFirst = []; $k = 0;
    foreach ($paras as $p) {
        if (empty($p['p']) || empty($p['list']) || ($p['level'] ?? 0) !== 0 || ($listLevels[$p['list']] ?? 0) < 1) continue;
        if (empty($seenFirst[$p['list']])) { $seenFirst[$p['list']] = true; continue; }
        $k++;
        // Docs ignores space-before between consecutive list items, but the padding of an invisible top
        // border (white, so it cannot be seen) does open the gap.
        $ops[] = ['start' => $p['s'], 'req' => ['updateParagraphStyle' => [
            'range' => ['startIndex' => $p['s'], 'endIndex' => $p['e']],
            'paragraphStyle' => ['borderTop' => [
                'color' => ['color' => ['rgbColor' => ['red' => 1, 'green' => 1, 'blue' => 1]]], 'width' => ['magnitude' => 0.25 + ($k % 2) * 0.25, 'unit' => 'PT'],   // alternate so neighbours are not merged into one box
                'padding' => ['magnitude' => 10, 'unit' => 'PT'], 'dashStyle' => 'SOLID']],
            'fields' => 'borderTop']]];
    }

    for ($i = 0; $i < $n; $i++) {
        $p = $paras[$i];
        // Signature tables (2 x 2, empty top-left cell): the top row must be tall enough to sign in.
        if (!empty($p['table'])) {
            if ($p['rows'] === 2 && $p['cols'] === 2 && $p['first'] === '') {
                $ops[] = ['start' => $p['s'], 'req' => ['updateTableRowStyle' => [
                    'tableStartLocation' => ['index' => $p['s']], 'rowIndices' => [0],
                    'tableRowStyle' => ['minRowHeight' => ['magnitude' => 72, 'unit' => 'PT'], 'preventOverflow' => true],
                    'fields' => 'minRowHeight,preventOverflow']]];
                $ops[] = ['start' => $p['s'], 'req' => ['updateTableRowStyle' => [
                    'tableStartLocation' => ['index' => $p['s']], 'rowIndices' => [1],
                    'tableRowStyle' => ['preventOverflow' => true], 'fields' => 'preventOverflow']]];
                // Keep the signing row on the same page as the names under it.
                foreach (($p['row0'] ?? []) as [$rs, $re]) {
                    $ops[] = ['start' => $rs, 'req' => ['updateParagraphStyle' => [
                        'range' => ['startIndex' => $rs, 'endIndex' => $re], 'paragraphStyle' => ['keepWithNext' => true], 'fields' => 'keepWithNext']]];
                }
            }
            continue;
        }
        if (empty($p['p'])) continue;
        $t = trim($p['text']);
        $rule = $exact[$t] ?? null;
        if ($rule === null) foreach ($prefix as $pre => $r) { if (strpos($t, $pre) === 0) { $rule = $r; break; } }
        if ($rule === null) continue;
        [$above, $below, $delNext] = $rule;
        $fields = []; $style = [];
        if ($above !== null) { $style['spaceAbove'] = ['magnitude' => $above, 'unit' => 'PT']; $fields[] = 'spaceAbove'; }
        if ($below !== null) { $style['spaceBelow'] = ['magnitude' => $below, 'unit' => 'PT']; $fields[] = 'spaceBelow'; }
        if ($fields) {
            $ops[] = ['start' => $p['s'], 'req' => ['updateParagraphStyle' => [
                'range' => ['startIndex' => $p['s'], 'endIndex' => $p['e']], 'paragraphStyle' => $style, 'fields' => implode(',', $fields)]]];
        }
        if ($delNext && isset($paras[$i + 1]) && !empty($paras[$i + 1]['p']) && trim($paras[$i + 1]['text']) === '') {
            $q = $paras[$i + 1];
            $ops[] = ['start' => $q['s'], 'req' => ['deleteContentRange' => ['range' => ['startIndex' => $q['s'], 'endIndex' => $q['e']]]]];
        }
    }
    usort($ops, fn($a, $b) => $b['start'] <=> $a['start']);
    return array_map(fn($o) => $o['req'], $ops);
}
