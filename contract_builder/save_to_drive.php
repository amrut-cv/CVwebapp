<?php
require_once __DIR__ . '/../session_guard.php';
require_once __DIR__ . '/../drive_secrets.php';
require_once __DIR__ . '/drive_upload.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;
}

// Renders the exact same document generate.php would for this POST data,
// but captured to a string instead of sent to the browser.
ob_start();
require __DIR__ . '/generate.php';
$html = ob_get_clean();

$docLabel = $isProposal ? 'Proposal' : 'Contract';
$dateStr  = $agreeDate ? fmtDate($agreeDate) : date('j F Y');
$nameParts = array_filter([$co ?: 'Client', $engLabel ?: null, $docLabel, $dateStr]);
$baseName = preg_replace('/\s+/', ' ', implode(' - ', $nameParts));

// "Save as Google Doc": always a brand-new Doc (v1, v2, ...) so earlier versions, and any
// edits people made in them, are never overwritten. The PDF path below overwrites instead.
if (($_POST['driveFormat'] ?? '') === 'gdoc') {
    try {
        $pdo = getDB();
        $email = $_SESSION['auth_email'];
        $draftId = (int)($_POST['draftId'] ?? 0);
        $col = $isProposal ? 'drive_docs_proposal' : 'drive_docs_contract';
        $versions = [];
        if ($draftId) {
            $chk = $pdo->prepare(
                "SELECT c.$col AS docs FROM contracts c
                 LEFT JOIN contract_shares cs ON cs.contract_id = c.id AND cs.shared_with_email = ?
                 WHERE c.id = ? AND (c.owner_email = ? OR cs.permission = 'edit')"
            );
            $chk->execute([$email, $draftId, $email]);
            $row = $chk->fetch();
            if (!$row) { http_response_code(403); echo json_encode(['error' => 'You do not have edit access to this draft']); exit; }
            $versions = json_decode((string)($row['docs'] ?? ''), true) ?: [];
        }
        $next = ($versions ? max(array_column($versions, 'v')) : 0) + 1;
        $docName = $baseName . ' - v' . $next;

        $docsErr = drive_docs_api_unavailable_reason();
        $file = drive_create_google_doc(drive_prepare_html_for_docs($docsErr === null ? drive_mark_structure_for_docs($html) : $html), $docName, GOOGLE_DRIVE_FOLDER_ID);
        // Page breaks and real legal numbering; the Doc is already usable if this step is not available.
        $fmt = $docsErr === null ? drive_docs_apply_structure($file['id'] ?? '') : ['ok' => false, 'error' => $docsErr];

        $now = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
        $versions[] = ['v' => $next, 'id' => $file['id'] ?? null, 'url' => $file['webViewLink'] ?? null, 'name' => $docName, 'at' => $now->format('Y-m-d H:i:s')];
        if ($draftId) {
            $pdo->prepare("UPDATE contracts SET $col = ? WHERE id = ?")->execute([json_encode($versions), $draftId]);
        }
        echo json_encode(['ok' => true, 'format' => 'gdoc', 'webViewLink' => $file['webViewLink'] ?? null, 'fileId' => $file['id'] ?? null,
                          'filename' => $docName, 'version' => $next, 'versions' => $versions,
                          'formatted' => $fmt['ok'], 'formatError' => $fmt['error']]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

$tmpBase = tempnam(sys_get_temp_dir(), 'cvcontract_');
$htmlPath = $tmpBase . '.html';
$pdfPath  = $tmpBase . '.pdf';
unlink($tmpBase);
file_put_contents($htmlPath, $html);

try {
    $cmd = sprintf(
        'timeout 30 google-chrome-stable --headless --disable-gpu --no-sandbox ' .
        '--print-to-pdf=%s --no-pdf-header-footer --virtual-time-budget=10000 %s 2>&1',
        escapeshellarg($pdfPath),
        escapeshellarg('file://' . $htmlPath)
    );
    $output = shell_exec($cmd);

    if (!is_file($pdfPath) || filesize($pdfPath) === 0) {
        throw new RuntimeException('PDF rendering failed: ' . $output);
    }

    $filename = $baseName . '.pdf';

    $existingFileId = trim((string)($_POST['driveFileId'] ?? ''));
    if ($existingFileId) {
        try {
            $file = drive_update_pdf($existingFileId, $pdfPath, $filename);
        } catch (DriveFileNotFoundException $e) {
            $file = drive_upload_pdf($pdfPath, $filename, GOOGLE_DRIVE_FOLDER_ID);
        }
    } else {
        $file = drive_upload_pdf($pdfPath, $filename, GOOGLE_DRIVE_FOLDER_ID);
    }

    echo json_encode(['ok' => true, 'webViewLink' => $file['webViewLink'] ?? null, 'fileId' => $file['id'] ?? null, 'filename' => $filename]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
} finally {
    if (is_file($htmlPath)) unlink($htmlPath);
    if (is_file($pdfPath))  unlink($pdfPath);
}
