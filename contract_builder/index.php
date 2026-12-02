<?php
require __DIR__ . '/../session_guard.php';
require_module_access('contract_builder');
require_once __DIR__ . '/../db.php';

$pdo = getDB();
$rows = $pdo->query("SELECT id, list_key, label, sort_order FROM list_items ORDER BY list_key, sort_order, id")->fetchAll();
$caseStudies = $pdo->query("SELECT id, name, description FROM case_studies ORDER BY sort_order, id")->fetchAll();
$engagementTypes = $pdo->query("SELECT * FROM engagement_types ORDER BY sort_order, id")->fetchAll();
$currentEmail = $_SESSION['auth_email'];
$allUsers = $pdo->prepare("SELECT email, name FROM users WHERE email != ? ORDER BY name, email");
$allUsers->execute([$currentEmail]);
$allUsers = $allUsers->fetchAll();
$lists = [];
foreach ($rows as $r) {
    $lists[$r['list_key']][] = $r;
}
$scopeContractLabels = require __DIR__ . '/scope_labels.php';

// Determine view-only at page-load time (PHP) when ?id= is present
$pageViewOnly    = false;
$pageFileName    = '';
$pageLoadId      = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($pageLoadId) {
    $chk = $pdo->prepare(
        "SELECT c.client_name,
                CASE WHEN c.owner_email = ? THEN 'owner' ELSE cs.permission END AS perm
         FROM contracts c
         LEFT JOIN contract_shares cs ON cs.contract_id = c.id AND cs.shared_with_email = ?
         WHERE c.id = ? AND (c.owner_email = ? OR cs.shared_with_email = ?)"
    );
    $chk->execute([$currentEmail, $currentEmail, $pageLoadId, $currentEmail, $currentEmail]);
    $chkRow = $chk->fetch();
    $pageViewOnly = ($chkRow && $chkRow['perm'] === 'view');
    $pageFileName = $chkRow ? $chkRow['client_name'] : '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>CoreVoice — Contract Builder</title>
  <link href="/CVwebapp/assets/quill.snow.css" rel="stylesheet">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    :root {
      --brand:       #1a1a2e;
      --accent:      #e94560;
      --accent-light:#fde8ec;
      --bg:          #f7f8fc;
      --white:       #ffffff;
      --border:      #e2e5ef;
      --text:        #1c1c2e;
      --muted:       #6b7280;
      --step-done:   #10b981;
      --radius:      10px;
      --shadow:      0 2px 16px rgba(0,0,0,.08);
    }

    body {
      font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
      background: var(--bg);
      color: var(--text);
      min-height: 100vh;
    }

    /* Header */
    header {
      background: var(--brand);
      color: white;
      padding: 18px 32px;
      display: flex;
      align-items: center;
      gap: 12px;
    }
    header .logo       { font-size: 1.3rem; font-weight: 700; letter-spacing: .5px; }
    header .logo span  { color: var(--accent); }
    header .sep        { opacity: .3; }
    header .sub        { font-size: .82rem; opacity: .55; }
    header .header-actions { margin-left: auto; display: flex; gap: 8px; }
    .btn-header {
      background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.2);
      border-radius: 6px; padding: 6px 14px; font-size: .78rem; font-weight: 600;
      cursor: pointer; font-family: inherit; transition: background .15s;
      text-decoration: none; display: inline-flex; align-items: center;
    }
    .btn-header:hover { background: rgba(255,255,255,.22); }
    .btn-header.accent { background: var(--accent); border-color: var(--accent); }
    .btn-header.accent:hover { opacity: .88; }

    /* Drafts panel */
    .drafts-overlay {
      position: fixed; inset: 0; background: rgba(0,0,0,.35);
      z-index: 1000; display: flex; justify-content: flex-end;
    }
    .drafts-overlay.hidden { display: none; }
    .drafts-drawer {
      width: 380px; max-width: 100%; background: #fff;
      height: 100%; display: flex; flex-direction: column;
      box-shadow: -4px 0 24px rgba(0,0,0,.12);
    }
    .drafts-drawer-head {
      padding: 20px 24px; border-bottom: 1px solid var(--border);
      display: flex; align-items: center; justify-content: space-between;
      background: var(--brand); color: #fff;
    }
    .drafts-drawer-head span { font-weight: 700; font-size: .95rem; }
    .drafts-close { background: none; border: none; color: #fff; font-size: 1.2rem; cursor: pointer; opacity: .7; }
    .drafts-close:hover { opacity: 1; }
    .drafts-body { flex: 1; overflow-y: auto; padding: 16px; }
    .draft-item {
      border: 1px solid var(--border); border-radius: 8px; padding: 14px 16px;
      margin-bottom: 10px; cursor: pointer; transition: border-color .15s, box-shadow .15s;
      display: flex; align-items: center; gap: 12px;
    }
    .draft-item:hover { border-color: var(--accent); box-shadow: 0 2px 8px rgba(0,0,0,.06); }
    .draft-item-info { flex: 1; min-width: 0; }
    .draft-item-name { font-weight: 600; font-size: .88rem; color: var(--text); margin-bottom: 3px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .draft-item-date { font-size: .75rem; color: var(--muted); }
    .draft-delete {
      background: none; border: none; color: #d1d5db; font-size: 1rem;
      cursor: pointer; padding: 4px; border-radius: 4px; flex-shrink: 0;
    }
    .draft-delete:hover { color: #ef4444; background: #fef2f2; }
    .drafts-empty { text-align: center; padding: 48px 24px; color: var(--muted); font-size: .88rem; }

    /* Toast */
    .toast {
      position: fixed; bottom: 28px; left: 50%; transform: translateX(-50%);
      background: #1a1a2e; color: #fff; padding: 10px 20px;
      border-radius: 8px; font-size: .83rem; font-weight: 600;
      z-index: 2000; opacity: 0; transition: opacity .2s;
      pointer-events: none;
    }
    .toast.show { opacity: 1; }

    /* Layout */
    .wrapper { max-width: 860px; margin: 40px auto 80px; padding: 0 16px; }

    /* Stepper */
    .stepper {
      display: flex; align-items: flex-start; justify-content: space-between;
      margin-bottom: 36px; position: relative;
    }
    .stepper::before {
      content: ''; position: absolute; top: 18px; left: 0; right: 0;
      height: 2px; background: var(--border); z-index: 0;
    }
    .step-item {
      display: flex; flex-direction: column; align-items: center;
      gap: 6px; flex: 1; position: relative; z-index: 1; cursor: pointer;
    }
    .step-item:hover .step-circle { border-color: var(--accent); color: var(--accent); }
    .step-item.active:hover .step-circle,
    .step-item.done:hover   .step-circle { opacity: .85; }
    .step-circle {
      width: 36px; height: 36px; border-radius: 50%;
      background: var(--white); border: 2px solid var(--border);
      display: flex; align-items: center; justify-content: center;
      font-size: .85rem; font-weight: 600; color: var(--muted); transition: all .25s;
    }
    .step-item.active .step-circle { background: var(--accent); border-color: var(--accent); color: white; }
    .step-item.done   .step-circle { background: var(--step-done); border-color: var(--step-done); color: white; }
    .step-label { font-size: .72rem; color: var(--muted); text-align: center; max-width: 80px; line-height: 1.3; }
    .step-item.active .step-label { color: var(--accent); font-weight: 600; }
    .step-item.done   .step-label { color: var(--step-done); }

    /* Card */
    .card { background: var(--white); border-radius: var(--radius); box-shadow: var(--shadow); padding: 36px 40px; }
    .card-title    { font-size: 1.35rem; font-weight: 700; color: var(--brand); margin-bottom: 6px; }
    .card-subtitle { font-size: .9rem; color: var(--muted); margin-bottom: 28px; }

    /* Form elements */
    .field-group        { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
    .field-group.single { grid-template-columns: 1fr; }
    .field            { display: flex; flex-direction: column; gap: 6px; margin-bottom: 18px; }
    .field label      { font-size: .82rem; font-weight: 600; color: var(--text); }
    .field label .req { color: var(--accent); margin-left: 2px; }
    .field input, .field select, .field textarea {
      border: 1.5px solid var(--border); border-radius: 7px;
      padding: 10px 13px; font-size: .9rem; color: var(--text);
      outline: none; transition: border .2s; background: white; font-family: inherit;
    }
    .field input:focus, .field select:focus, .field textarea:focus { border-color: var(--accent); }
    .field textarea { resize: vertical; min-height: 90px; }
    .field .hint    { font-size: .75rem; color: var(--muted); }

    /* Section head */
    .section-head {
      font-size: .78rem; font-weight: 700; text-transform: uppercase;
      letter-spacing: .08em; color: var(--muted);
      margin: 24px 0 12px; padding-bottom: 6px; border-bottom: 1px solid var(--border);
    }

    /* Checkbox grid */
    .check-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; margin-bottom: 4px; }
    .check-item {
      display: flex; align-items: flex-start; gap: 9px;
      padding: 10px 12px; border: 1.5px solid var(--border);
      border-radius: 8px; cursor: pointer;
      transition: border .2s, background .2s;
      font-size: .85rem; line-height: 1.35;
    }
    .check-item:hover { border-color: var(--accent); background: var(--accent-light); }
    .check-item input[type="checkbox"] { margin-top: 2px; accent-color: var(--accent); flex-shrink: 0; }
    .check-item .check-text { flex: 1; }
    .check-item.custom-check { border-style: dashed; }
    .check-remove {
      background: none; border: none; color: var(--muted); cursor: pointer;
      font-size: 15px; line-height: 1; padding: 0 2px; margin-left: auto; flex-shrink: 0;
    }
    .check-remove:hover { color: var(--accent); }

    /* Brief add row */
    .check-add-row { display: flex; gap: 8px; margin-top: 10px; margin-bottom: 4px; }
    .check-add-input {
      flex: 1; border: 1.5px solid var(--border); border-radius: 7px;
      padding: 8px 12px; font-size: .85rem; outline: none; font-family: inherit;
      color: var(--text); background: white;
    }
    .check-add-input:focus { border-color: var(--accent); }
    .check-add-btn {
      padding: 8px 14px; background: var(--white); border: 1.5px solid var(--border);
      border-radius: 7px; font-size: .82rem; font-weight: 600; cursor: pointer;
      font-family: inherit; color: var(--text); white-space: nowrap;
    }
    .check-add-btn:hover { border-color: var(--accent); color: var(--accent); }

    /* Scope chips */
    .scope-chips { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0 4px; }
    .scope-chip {
      display: inline-flex; align-items: center; gap: 4px;
      padding: 5px 13px; border-radius: 20px; border: 1.5px solid var(--border);
      font-size: .82rem; cursor: pointer; user-select: none;
      color: var(--muted); background: var(--white);
      transition: border-color .15s, color .15s, background .15s; line-height: 1.4;
    }
    .scope-chip:hover { border-color: var(--accent); color: var(--accent); }
    .scope-chip.selected { border-color: var(--accent); background: var(--accent-light); color: var(--accent); }
    .scope-chip.custom { border-style: dashed; }
    .chip-remove { font-size: 14px; line-height: 1; opacity: .5; margin-left: 3px; }
    .chip-remove:hover { opacity: 1; }
    .scope-add-row { display: flex; gap: 8px; margin-top: 10px; margin-bottom: 4px; }
    .scope-add-input { flex: 1; border: 1.5px solid var(--border); border-radius: 7px; padding: 8px 12px; font-size: .85rem; outline: none; font-family: inherit; color: var(--text); background: white; }
    .scope-add-input:focus { border-color: var(--accent); }
    .scope-add-btn { padding: 8px 14px; background: var(--white); border: 1.5px solid var(--border); border-radius: 7px; font-size: .82rem; font-weight: 600; cursor: pointer; font-family: inherit; color: var(--text); white-space: nowrap; }
    .scope-add-btn:hover { border-color: var(--accent); color: var(--accent); }

    /* Scope review (step 5) */
    .scope-qty-cat { font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; color: var(--muted); margin: 18px 0 8px; }
    .scope-qty-cat:first-child { margin-top: 0; }
    .scope-qty-row { display: flex; align-items: center; gap: 10px; padding: 7px 0; border-bottom: 1px solid var(--border); }
    .scope-qty-label { flex: 1; font-size: .87rem; color: var(--text); }
    .scope-qty-input { width: 160px; border: 1.5px solid var(--border); border-radius: 7px; padding: 6px 10px; font-size: .82rem; outline: none; font-family: inherit; color: var(--text); background: white; }
    .scope-qty-input:focus { border-color: var(--accent); }
    .scope-qty-empty { font-size: .87rem; color: var(--muted); font-style: italic; }
    .scope-preview-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-top: 24px; }
    .scope-preview-col-title { font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; color: var(--muted); margin-bottom: 8px; }
    .scope-preview-box { border: 1.5px solid var(--border); border-radius: var(--radius); padding: 16px; background: #fafafa; font-size: .85rem; color: var(--text); }
    .scope-preview-box .sp-cat { font-weight: 700; font-size: .8rem; margin: 12px 0 4px; }
    .scope-preview-box .sp-cat:first-child { margin-top: 0; }
    .scope-preview-box ul { margin: 0; padding-left: 1.3em; }
    .scope-preview-box li { margin-bottom: 4px; line-height: 1.5; }
    @media (max-width: 720px) { .scope-preview-grid { grid-template-columns: 1fr; } }

    /* Quill rich text editor */
    .rte-wrap .ql-toolbar.ql-snow { border: 1.5px solid var(--border); border-radius: 7px 7px 0 0; padding: 6px 10px; background: #fafafa; }
    .rte-wrap .ql-container.ql-snow { border: 1.5px solid var(--border); border-top: none; border-radius: 0 0 7px 7px; font-size: .9rem; font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; }
    .rte-wrap .ql-editor { min-height: 90px; padding: 10px 13px; color: var(--text); line-height: 1.65; }
    #clientSaidWrap .ql-editor { min-height: 120px; }
    .rte-wrap .ql-editor.ql-blank::before { color: var(--muted); font-style: normal; left: 13px; right: 13px; }
    .rte-wrap:focus-within .ql-toolbar.ql-snow,
    .rte-wrap:focus-within .ql-container.ql-snow { border-color: var(--accent); }
    .rte-wrap .ql-snow .ql-stroke { stroke: var(--muted); }
    .rte-wrap .ql-snow .ql-fill { fill: var(--muted); }
    .rte-wrap .ql-snow.ql-toolbar button:hover .ql-stroke { stroke: var(--accent); }
    .rte-wrap .ql-editor ul, .rte-wrap .ql-editor ol { padding-left: 1.2em; }

    /* Engagement cards */
    .eng-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 14px; margin-bottom: 8px; }
    .eng-card {
      border: 2px solid var(--border); border-radius: var(--radius);
      padding: 16px; cursor: pointer; transition: all .2s; position: relative;
    }
    .eng-card:hover    { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-light); }
    .eng-card.selected { border-color: var(--accent); background: var(--accent-light); }
    .eng-card .eng-badges { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
    .eng-card .badge { display: inline-block; font-size: .67rem; font-weight: 600; padding: 2px 7px; border-radius: 20px; background: #e0e7ff; color: #3730a3; }
    .eng-card .eng-title { font-weight: 700; font-size: .9rem; margin-bottom: 6px; }
    .eng-card .eng-desc  { font-size: .78rem; color: var(--muted); line-height: 1.4; }
    .eng-card.selected::after { content: '✓'; position: absolute; top: 10px; right: 12px; color: var(--accent); font-weight: 700; }

    /* Output cards */
    .output-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin-bottom: 24px; }
    .output-card { border: 2px solid var(--border); border-radius: var(--radius); padding: 22px; cursor: pointer; transition: all .2s; }
    .output-card:hover    { border-color: var(--accent); }
    .output-card.selected { border-color: var(--accent); background: var(--accent-light); }
    .output-card .out-tag  { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--muted); margin-bottom: 8px; }
    .output-card .out-title{ font-weight: 700; font-size: 1rem; margin-bottom: 6px; }
    .output-card .out-desc { font-size: .8rem; color: var(--muted); line-height: 1.45; margin-bottom: 14px; }
    .output-card .out-btn  { display: inline-block; margin: 0 8px 8px 0; padding: 9px 18px; background: var(--accent); color: white; border-radius: 7px; font-size: .82rem; font-weight: 600; border: none; cursor: pointer; font-family: inherit; }
    .output-card.selected .out-btn { background: var(--brand); }
    .output-card .out-btn-secondary { display: inline-block; margin: 0 8px 8px 0; padding: 9px 18px; background: transparent; color: var(--brand); border: 1.5px solid var(--border); border-radius: 7px; font-size: .82rem; font-weight: 600; cursor: pointer; font-family: inherit; }
    .output-card .out-btn-secondary:hover { border-color: var(--accent); color: var(--accent); }
    .output-card .out-btn-secondary:disabled { opacity: .6; cursor: default; }
    .output-card .out-hint { font-size: .75rem; color: var(--muted); line-height: 1.5; margin-top: 10px; }
    .output-card .drive-result { margin-top: 10px; font-size: .8rem; color: var(--muted); }
    .output-card .drive-result a { color: var(--accent); font-weight: 600; text-decoration: none; }
    .output-card .drive-result a:hover { text-decoration: underline; }
    .output-card .drive-result.error { color: var(--accent); }
    .output-card .drive-result .drive-result-note { display: block; margin-top: 2px; font-size: .75rem; opacity: .8; }

    /* Radio pills */
    .radio-group { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; }
    .radio-pill { display: flex; align-items: center; gap: 7px; padding: 9px 16px; border: 1.5px solid var(--border); border-radius: 30px; cursor: pointer; font-size: .85rem; font-weight: 500; transition: all .2s; }
    .radio-pill:hover  { border-color: var(--accent); }
    .radio-pill input  { accent-color: var(--accent); }
    .radio-pill.active { border-color: var(--accent); background: var(--accent-light); color: var(--accent); }

    /* Message box */
    .cs-pick-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; margin-bottom: 8px; }
    .cs-pick-card { border: 2px solid var(--border); border-radius: var(--radius); padding: 16px; cursor: pointer; transition: border-color .15s, background .15s; }
    .cs-pick-card:hover { border-color: var(--accent); }
    .cs-pick-card.selected { border-color: var(--accent); background: var(--accent-light); }
    .cs-pick-card.disabled { opacity: .45; cursor: default; pointer-events: none; }
    .cs-pick-name { font-weight: 700; font-size: .88rem; margin-bottom: 5px; color: var(--text); }
    .cs-pick-desc { font-size: .76rem; color: var(--muted); line-height: 1.5; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
    .cs-pick-card.selected .cs-pick-name { color: var(--accent); }
    .cs-pick-card.selected .cs-pick-desc { color: var(--text); }
    .cs-count { font-size: .78rem; color: var(--muted); margin-bottom: 18px; }
    .cs-empty { font-size: .85rem; color: var(--muted); padding: 12px 0; margin-bottom: 18px; }

    .share-gate { font-size: .83rem; color: var(--muted); padding: 8px 0 20px; }
    .share-add-row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 14px; }
    .share-select { flex: 1; min-width: 200px; border: 1.5px solid var(--border); border-radius: 8px; padding: 8px 12px; font-size: .85rem; font-family: inherit; color: var(--text); background: var(--bg); outline: none; }
    .share-select:focus { border-color: var(--accent); }
    .share-perm-sel { border: 1.5px solid var(--border); border-radius: 8px; padding: 8px 12px; font-size: .85rem; font-family: inherit; color: var(--text); background: var(--bg); outline: none; }
    .share-perm-sel:focus { border-color: var(--accent); }
    .share-btn { padding: 8px 16px; background: var(--accent); color: #fff; border: none; border-radius: 8px; font-size: .83rem; font-weight: 600; cursor: pointer; font-family: inherit; white-space: nowrap; }
    .share-btn:hover { opacity: .88; }
    .share-list { margin-bottom: 10px; }
    .share-row { display: flex; align-items: center; gap: 10px; padding: 9px 12px; border: 1px solid var(--border); border-radius: 8px; margin-bottom: 6px; background: var(--white); }
    .share-who { flex: 1; font-size: .85rem; color: var(--text); }
    .share-addr { color: var(--muted); font-size: .78rem; }
    .share-perm-tag { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; padding: 2px 8px; border-radius: 20px; background: #f3f4f6; color: var(--muted); }
    .share-perm-tag.edit { background: #dbeafe; color: #1e40af; }
    .share-remove { border: none; background: none; color: var(--muted); cursor: pointer; font-size: 16px; padding: 2px 4px; border-radius: 4px; line-height: 1; }
    .share-remove:hover { color: var(--accent); background: var(--accent-light); }
    .share-empty { font-size: .82rem; color: var(--muted); padding: 4px 0 8px; }

    .msg-box { border: 1.5px solid var(--border); border-radius: var(--radius); padding: 20px; background: #fafafa; margin-bottom: 20px; }
    .msg-box textarea { width: 100%; border: none; background: transparent; font-size: .9rem; color: var(--text); resize: vertical; min-height: 140px; outline: none; font-family: inherit; line-height: 1.65; }
    .msg-meta { display: flex; gap: 14px; flex-wrap: wrap; margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--border); }
    .msg-meta input { border: 1px solid var(--border); border-radius: 6px; padding: 6px 10px; font-size: .82rem; flex: 1; min-width: 140px; outline: none; }
    .msg-meta input:focus { border-color: var(--accent); }

    /* Nav row */
    .nav-row { display: flex; justify-content: space-between; align-items: center; margin-top: 32px; padding-top: 24px; border-top: 1px solid var(--border); }
    .btn         { padding: 11px 26px; border-radius: 8px; font-size: .9rem; font-weight: 600; cursor: pointer; border: none; transition: all .2s; font-family: inherit; }
    .btn-primary { background: var(--accent); color: white; }
    .btn-primary:hover { background: #c73652; }
    .btn-secondary { background: var(--white); color: var(--text); border: 1.5px solid var(--border); }
    .btn-secondary:hover { border-color: var(--accent); color: var(--accent); }
    .btn-ghost { background: none; border: none; color: var(--accent); font-size: .83rem; cursor: pointer; padding: 6px 0; text-decoration: underline; font-family: inherit; }

    /* Utility */
    .hidden { display: none !important; }
    .mt-4   { margin-top: 16px; }
    .text-muted { color: var(--muted); font-size: .83rem; }

    /* Footer */
    .page-footer { text-align: center; margin-top: 48px; font-size: .75rem; color: var(--muted); }

    /* Responsive */
    @media (max-width: 640px) {
      .card { padding: 24px 18px; }
      .field-group { grid-template-columns: 1fr; }
      .output-grid { grid-template-columns: 1fr; }
      .stepper { gap: 4px; }
      .step-label { font-size: .65rem; max-width: 60px; }
    }
  </style>
</head>
<body>

<header>
  <div class="logo">Core<span>Voice</span></div>
  <span class="sep">·</span>
  <span class="sub">Contract builder</span>
  <span id="headerFileName" style="font-size:.8rem;color:rgba(255,255,255,.55);margin-left:10px;font-weight:400;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= $pageFileName ? '— ' . htmlspecialchars($pageFileName) : '' ?></span>
  <div class="header-actions">
    <a href="/CVwebapp/" class="btn-header">&#x2190; Home</a>
    <a href="/CVwebapp/admin/lists.php" class="btn-header">Manage lists</a>
    <button class="btn-header" onclick="openDraftsPanel()">Files</button>
    <button class="btn-header accent" id="saveBtn" onclick="saveDraft()"<?= $pageViewOnly ? ' disabled style="opacity:.4" title="View only"' : '' ?>>Save</button>
  </div>
</header>
<div id="viewOnlyBanner" style="display:<?= $pageViewOnly ? 'block' : 'none' ?>;background:#fef3c7;border-bottom:2px solid #fcd34d;padding:9px 24px;font-size:.83rem;color:#92400e;text-align:center;position:sticky;top:0;z-index:50;">
  You have <strong>view-only</strong> access &mdash; changes will not be saved.
</div>

<!-- Drafts panel -->
<div class="drafts-overlay hidden" id="draftsOverlay" onclick="if(event.target===this)closeDraftsPanel()">
  <div class="drafts-drawer">
    <div class="drafts-drawer-head">
      <span>Files</span>
      <button class="drafts-close" onclick="closeDraftsPanel()">&#x2715;</button>
    </div>
    <div class="drafts-body" id="draftsList"></div>
  </div>
</div>

<!-- Toast -->
<div class="toast" id="toast"></div>

<div class="wrapper">

  <!-- Stepper -->
  <div class="stepper" id="stepper">
    <div class="step-item active" data-step="1" onclick="goTo(1)"><div class="step-circle">1</div><div class="step-label">Client details</div></div>
    <div class="step-item"        data-step="2" onclick="goTo(2)"><div class="step-circle">2</div><div class="step-label">Business brief</div></div>
    <div class="step-item"        data-step="3" onclick="goTo(3)"><div class="step-circle">3</div><div class="step-label">Engagement type</div></div>
    <div class="step-item"        data-step="4" onclick="goTo(4)"><div class="step-circle">4</div><div class="step-label">Scope of work</div></div>
    <div class="step-item"        data-step="5" onclick="goTo(5)"><div class="step-circle">5</div><div class="step-label">Review scope</div></div>
    <div class="step-item"        data-step="6" onclick="goTo(6)"><div class="step-circle">6</div><div class="step-label">Fee &amp; payment</div></div>
    <div class="step-item"        data-step="7" onclick="goTo(7)"><div class="step-circle">7</div><div class="step-label">Generate</div></div>
  </div>

  <!-- STEP 1: Client Details -->
  <div class="card" id="step1">
    <div class="card-title">Who are we working with?</div>
    <div class="card-subtitle">Basic company and signatory details for the agreement.</div>
    <button type="button" class="btn btn-secondary" style="margin-bottom:16px" onclick="copyProspectQuestions()">
      <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
      Copy questions for prospect
    </button>

    <div class="field-group">
      <div class="field">
        <label>Company legal name <span class="req">*</span></label>
        <input type="text" id="companyName" placeholder="e.g. Acme Technologies Pvt Ltd" />
      </div>
      <div class="field">
        <label>Company type</label>
        <select id="companyType">
          <option value="">Select type</option>
          <option>Private Limited</option>
          <option>LLP</option>
          <option>Inc (Delaware)</option>
          <option>Ltd (UK)</option>
          <option>Other</option>
        </select>
      </div>
    </div>

    <div class="field-group">
      <div class="field">
        <label>CIN / Registration no.</label>
        <input type="text" id="cin" placeholder="e.g. U72900MH2018PTC123456" />
      </div>
      <div class="field">
        <label>GST number</label>
        <input type="text" id="gst" placeholder="e.g. 27AADCB2230M1ZT" />
      </div>
    </div>

    <div class="field">
      <label>Registered address <span class="req">*</span></label>
      <textarea id="address" placeholder="Full registered address of the company"></textarea>
    </div>

    <div class="field-group">
      <div class="field">
        <label>Signatory name <span class="req">*</span></label>
        <input type="text" id="signatoryName" placeholder="Full name" />
      </div>
      <div class="field">
        <label>Designation <span class="req">*</span></label>
        <input type="text" id="designation" placeholder="e.g. CEO, Director" />
      </div>
    </div>

    <div class="field-group">
      <div class="field">
        <label>Signatory email</label>
        <input type="email" id="signatoryEmail" placeholder="signatory@company.com" />
      </div>
      <div class="field">
        <label>Agreement date <span class="req">*</span></label>
        <input type="date" id="agreementDate" />
      </div>
    </div>

    <div class="field">
      <label>Client's business — one line <span class="req">*</span></label>
      <input type="text" id="bizDescription" placeholder="e.g. builds AI-powered compliance tools for mid-market financial firms" />
      <span class="hint">Goes into the WHEREAS clause. Start with a verb.</span>
    </div>

    <div class="nav-row">
      <button class="btn-ghost" id="sampleDataBtn" style="display:none" onclick="fillSampleData()">&#x26A1; Fill with sample data</button>
      <button class="btn btn-primary" onclick="goTo(2)">Next: Business brief &#x2192;</button>
    </div>
  </div>

  <!-- STEP 2: Business Brief -->
  <div class="card hidden" id="step2">
    <div class="card-title">What did the client say?</div>
    <div class="card-subtitle">Capture the conversation. This shapes the engagement recommendation and appears in the proposal.</div>

    <div class="field">
      <label>What did the client say? <span class="req">*</span></label>
      <div class="rte-wrap" id="clientSaidWrap"></div>
      <input type="hidden" id="clientSaid" />
    </div>

    <?php
    $briefSections = [
        ['key' => 'brief_sales',        'label' => 'Sales triggers',                   'section' => 'sales',        'id' => 'briefSalesChips'],
        ['key' => 'brief_messaging',    'label' => 'Messaging / Positioning triggers', 'section' => 'messaging',    'id' => 'briefMessagingChips'],
        ['key' => 'brief_mkt_strategy', 'label' => 'Marketing strategy triggers',      'section' => 'mkt_strategy', 'id' => 'briefMktStrategyChips'],
        ['key' => 'brief_structure',    'label' => 'Existing marketing structure',      'section' => 'structure',    'id' => 'briefStructureChips'],
        ['key' => 'brief_engagement',   'label' => 'About the engagement',             'section' => 'engagement',   'id' => 'briefEngagementChips'],
    ];
    foreach ($briefSections as $bs):
        $items   = $lists[$bs['key']] ?? [];
        $sec     = htmlspecialchars($bs['section']);
        $chipsId = htmlspecialchars($bs['id']);
        $ph      = htmlspecialchars('Add to ' . $bs['label'] . '...');
    ?>
    <div class="section-head"><?= htmlspecialchars($bs['label']) ?></div>
    <div class="scope-chips" id="<?= $chipsId ?>">
      <?php foreach ($items as $item):
        $val = htmlspecialchars($item['label']);
      ?>
      <span class="scope-chip" data-section="<?= $sec ?>" data-value="<?= $val ?>"
        onclick="toggleScopeChip(this)"><?= $val ?></span>
      <?php endforeach; ?>
    </div>
    <div class="scope-add-row">
      <input type="text" class="scope-add-input" placeholder="<?= $ph ?>"
        onkeydown="if(event.key==='Enter'){event.preventDefault();addScopeItem('<?= $chipsId ?>','<?= $sec ?>',this)}" />
      <button type="button" class="scope-add-btn"
        onclick="addScopeItem('<?= $chipsId ?>','<?= $sec ?>',this.previousElementSibling)">+ Add</button>
    </div>
    <?php endforeach; ?>

    <div class="nav-row">
      <button class="btn btn-secondary" onclick="goTo(1)">&#x2190; Back</button>
      <button class="btn btn-primary" onclick="goTo(3)">Next: Engagement type &#x2192;</button>
    </div>
  </div>

  <!-- STEP 3: Engagement Type -->
  <div class="card hidden" id="step3">
    <div class="card-title">Select the type of engagement.</div>
    <div class="card-subtitle">Pick one, or combine up to two: 1 retainership + 1 project, or 2 projects. Custom scope must stand alone.</div>

    <div class="eng-grid">
      <?php foreach ($engagementTypes as $et): ?>
        <div class="eng-card" data-eng="<?= htmlspecialchars($et['type_key']) ?>" data-category="<?= htmlspecialchars($et['category']) ?>" onclick="selectEng(this)">
          <div class="eng-badges">
            <span class="badge"><?= htmlspecialchars($et['category']) ?></span>
            <?php if ($et['duration_tag']): ?><span class="badge"><?= htmlspecialchars($et['duration_tag']) ?></span><?php endif ?>
          </div>
          <div class="eng-title"><?= htmlspecialchars($et['label']) ?></div>
          <div class="eng-desc"><?= htmlspecialchars($et['description']) ?></div>
        </div>
      <?php endforeach ?>
    </div>

    <div class="field-group mt-4">
      <div class="field">
        <label>Duration <span class="req">*</span></label>
        <select id="duration">
          <option value="">Select duration</option>
          <option>1 month</option>
          <option>2 months</option>
          <option>3 months</option>
          <option>4 months</option>
          <option>5 months</option>
          <option>6 months</option>
          <option>12 months</option>
          <option>Ongoing</option>
          <option>Custom</option>
        </select>
      </div>
      <div class="field">
        <label>Effective from</label>
        <input type="date" id="effectiveDate" />
      </div>
    </div>

    <div class="nav-row">
      <button class="btn btn-secondary" onclick="goTo(2)">&#x2190; Back</button>
      <button class="btn btn-primary" onclick="goTo(4)">Next: Scope of work &#x2192;</button>
    </div>
  </div>

  <!-- STEP 4: Scope of Work -->
  <div class="card hidden" id="step4">
    <div class="card-title">Scope of work</div>
    <div class="card-subtitle">Set the objective and select services for Annexure A.</div>

    <div class="section-head">Annexure A source</div>
    <div class="radio-group" id="annexModeGroup">
      <label class="radio-pill active" onclick="selectPill(this, 'annexModeGroup'); applyAnnexMode('build')"><input type="radio" name="annexMode" value="build" checked /> Build from scope</label>
      <label class="radio-pill" onclick="selectPill(this, 'annexModeGroup'); applyAnnexMode('asis')"><input type="radio" name="annexMode" value="asis" /> Use the client&rsquo;s Annexure A as provided</label>
    </div>

    <div class="field">
      <label>Marketing objective <span class="req" id="objReq">*</span><span class="text-muted hidden" id="objOpt"> (optional, shown in the proposal only)</span></label>
      <div class="rte-wrap" id="objectiveWrap"></div>
      <input type="hidden" id="objective" />
    </div>

    <div id="annexAsIsBox" class="hidden">
      <div class="field">
        <label>Client&rsquo;s Annexure A <span class="req">*</span></label>
        <div class="card-subtitle" style="margin-bottom:8px;">Paste it here. It replaces the scope, governance and notes in the contract&rsquo;s Annexure A and in the proposal&rsquo;s scope section, word for word. Bold, italics, underline, headings, lists and links are kept; tables are flattened to plain lines.</div>
        <div class="rte-wrap" id="annexAsIsWrap"></div>
        <input type="hidden" id="annexAsIs" />
      </div>
    </div>

    <div id="annexBuildBox">

    <?php
    $scopeSections = [
        ['key' => 'scope_strategy', 'label' => 'Strategy: Figure out...', 'section' => 'strategy', 'id' => 'strategyChips', 'ph' => 'Add to Figure out...'],
        ['key' => 'scope_content',  'label' => 'Content: Make these...',  'section' => 'content',  'id' => 'contentChips',  'ph' => 'Add to Make these...'],
        ['key' => 'scope_ops', 'label' => 'Marketing Ops: Setup and/or manage these...', 'section' => 'ops', 'id' => 'opsChips', 'ph' => 'Add to Setup/Manage...'],
    ];
    foreach ($scopeSections as $ss):
        $items   = $lists[$ss['key']] ?? [];
        $sec     = htmlspecialchars($ss['section']);
        $chipsId = htmlspecialchars($ss['id']);
        $ph      = htmlspecialchars($ss['ph']);
    ?>
    <div class="section-head"><?= htmlspecialchars($ss['label']) ?></div>
    <div class="scope-chips" id="<?= $chipsId ?>">
      <?php foreach ($items as $item):
        $val = htmlspecialchars($item['label']);
      ?>
      <span class="scope-chip" data-section="<?= $sec ?>" data-value="<?= $val ?>"
        onclick="toggleScopeChip(this)"><?= $val ?></span>
      <?php endforeach; ?>
    </div>
    <div class="scope-add-row">
      <input type="text" class="scope-add-input" placeholder="<?= $ph ?>"
        onkeydown="if(event.key==='Enter'){event.preventDefault();addScopeItem('<?= $chipsId ?>','<?= $sec ?>',this)}" />
      <button type="button" class="scope-add-btn"
        onclick="addScopeItem('<?= $chipsId ?>','<?= $sec ?>',this.previousElementSibling)">+ Add</button>
    </div>
    <?php endforeach; ?>

    <div class="section-head">Governance cadence</div>
    <div class="radio-group" id="cadenceGroup">
      <label class="radio-pill" onclick="selectPill(this, 'cadenceGroup')"><input type="radio" name="cadence" value="weekly" /> Weekly</label>
      <label class="radio-pill" onclick="selectPill(this, 'cadenceGroup')"><input type="radio" name="cadence" value="monthly" /> Monthly review</label>
      <label class="radio-pill" onclick="selectPill(this, 'cadenceGroup')"><input type="radio" name="cadence" value="quarterly" /> Quarterly review</label>
    </div>

    <div class="field">
      <label>Additional scope notes <span class="text-muted">(optional)</span></label>
      <input type="text" id="additionalScope" placeholder="Any exclusions, assumptions, or nuances" />
    </div>
    </div><!-- /annexBuildBox -->

    <div class="nav-row">
      <button class="btn btn-secondary" onclick="goTo(3)">&#x2190; Back</button>
      <button class="btn btn-primary" onclick="goTo(5)">Next: Review scope &#x2192;</button>
    </div>
  </div>

  <!-- STEP 5: Review scope -->
  <div class="card hidden" id="step5">
    <div class="card-title">Review scope</div>
    <div class="card-subtitle">Confirm what's in scope and add quantities where useful. This is exactly how it will appear in the Proposal and in Annexure A of the contract.</div>

    <div id="scopeQtyList"></div>

    <div class="scope-preview-grid">
      <div>
        <div class="scope-preview-col-title">Preview &mdash; Proposal</div>
        <div class="scope-preview-box" id="scopePreviewProposal"></div>
      </div>
      <div>
        <div class="scope-preview-col-title">Preview &mdash; Annexure A (Contract)</div>
        <div class="scope-preview-box" id="scopePreviewAnnex"></div>
      </div>
    </div>

    <div class="nav-row">
      <button class="btn btn-secondary" onclick="goTo(4)">&#x2190; Back</button>
      <button class="btn btn-primary" onclick="goTo(6)">Next: Fee &amp; payment &#x2192;</button>
    </div>
  </div>

  <!-- STEP 6: Fee & Payment -->
  <div class="card hidden" id="step6">
    <div class="card-title">Fee &amp; payment</div>
    <div class="card-subtitle">This will populate Annexure B.</div>

    <div class="section-head">Currency</div>
    <div class="radio-group" id="currencyGroup">
      <label class="radio-pill active" onclick="selectPill(this, 'currencyGroup')"><input type="radio" name="currency" value="INR" checked /> &#x20B9; INR</label>
      <label class="radio-pill"        onclick="selectPill(this, 'currencyGroup')"><input type="radio" name="currency" value="USD" /> $ USD</label>
    </div>

    <div class="section-head">Fee structure</div>
    <div class="radio-group" id="feeGroup">
      <label class="radio-pill" onclick="selectPill(this, 'feeGroup'); showFeeFields('retainer')"><input type="radio" name="feeType" value="retainer" /> Monthly retainer</label>
      <label class="radio-pill" onclick="selectPill(this, 'feeGroup'); showFeeFields('fixed')"><input type="radio" name="feeType" value="fixed" /> Fixed project fee</label>
      <label class="radio-pill" onclick="selectPill(this, 'feeGroup'); showFeeFields('milestone')"><input type="radio" name="feeType" value="milestone" /> Milestone-based</label>
    </div>

    <div id="retainerFields" class="hidden">
      <div class="field-group">
        <div class="field">
          <label>Monthly fee <span class="req">*</span></label>
          <input type="number" id="monthlyFee" placeholder="excl. GST" />
        </div>
        <div class="field">
          <label>Duration</label>
          <select id="retainerDuration">
            <option value="">Select</option>
            <option>2 months</option>
            <option>3 months</option>
            <option>4 months</option>
            <option>5 months</option>
            <option>6 months</option>
            <option>9 months</option>
            <option>12 months</option>
            <option>Ongoing</option>
          </select>
        </div>
      </div>
      <div class="field">
        <label>Payment terms</label>
        <div class="radio-group" id="retainerTermsGroup">
          <label class="radio-pill" onclick="selectPill(this,'retainerTermsGroup')"><input type="radio" name="retainerTerms" value="Net 15" /> Net 15</label>
          <label class="radio-pill" onclick="selectPill(this,'retainerTermsGroup')"><input type="radio" name="retainerTerms" value="Net 30" /> Net 30</label>
        </div>
      </div>
    </div>

    <div id="fixedFields" class="hidden">
      <div class="field-group">
        <div class="field">
          <label>Total fixed fee <span class="req">*</span></label>
          <input type="number" id="totalFee" placeholder="excl. GST" />
        </div>
        <div class="field">
          <label>Advance amount</label>
          <input type="number" id="fixedAdvance" placeholder="e.g. 250000" />
        </div>
      </div>
      <div class="field">
        <label>Payment terms</label>
        <div class="radio-group" id="fixedTermsGroup">
          <label class="radio-pill" onclick="selectPill(this,'fixedTermsGroup')"><input type="radio" name="fixedTerms" value="Net 15" /> Net 15</label>
          <label class="radio-pill" onclick="selectPill(this,'fixedTermsGroup')"><input type="radio" name="fixedTerms" value="Net 30" /> Net 30</label>
        </div>
      </div>
    </div>

    <div id="milestoneFields" class="hidden">
      <div class="field">
        <label>Advance <span class="req">*</span></label>
        <input type="number" id="msAdvanceAmt" placeholder="Amount, excl. GST" />
      </div>
      <div class="field-group">
        <div class="field">
          <label>Milestone 1 — description <span class="req">*</span></label>
          <input type="text" id="msM1Desc" placeholder="e.g. Deck + website completed" />
        </div>
        <div class="field">
          <label>Milestone 1 — amount <span class="req">*</span></label>
          <input type="number" id="msM1Amt" placeholder="Amount, excl. GST" />
        </div>
      </div>
      <div class="field-group">
        <div class="field">
          <label>Milestone 2 — description</label>
          <input type="text" id="msM2Desc" placeholder="Optional" />
        </div>
        <div class="field">
          <label>Milestone 2 — amount</label>
          <input type="number" id="msM2Amt" placeholder="Optional" />
        </div>
      </div>
      <div class="field-group">
        <div class="field">
          <label>Milestone 3 — description</label>
          <input type="text" id="msM3Desc" placeholder="Optional" />
        </div>
        <div class="field">
          <label>Milestone 3 — amount</label>
          <input type="number" id="msM3Amt" placeholder="Optional" />
        </div>
      </div>
      <div class="field-group">
        <div class="field">
          <label>Completion — description</label>
          <input type="text" id="msCompDesc" placeholder="Optional" />
        </div>
        <div class="field">
          <label>Completion — amount</label>
          <input type="number" id="msCompAmt" placeholder="Optional" />
        </div>
      </div>
      <div class="field">
        <label>Payment terms</label>
        <div class="radio-group" id="milestoneTermsGroup">
          <label class="radio-pill" onclick="selectPill(this,'milestoneTermsGroup')"><input type="radio" name="milestoneTerms" value="Net 15" /> Net 15</label>
          <label class="radio-pill" onclick="selectPill(this,'milestoneTermsGroup')"><input type="radio" name="milestoneTerms" value="Net 30" /> Net 30</label>
        </div>
      </div>
    </div>

    <div class="section-head">Out-of-pocket expenses</div>
    <div class="radio-group" id="expenseGroup">
      <label class="radio-pill" onclick="selectPill(this, 'expenseGroup')"><input type="radio" name="expenses" value="preapproved" /> Pre-approved and submitted for reimbursement</label>
      <label class="radio-pill" onclick="selectPill(this, 'expenseGroup')"><input type="radio" name="expenses" value="none" /> No OPE reimbursement</label>
    </div>

    <div class="field">
      <label>Additional payment notes <span class="text-muted">(optional)</span></label>
      <input type="text" id="paymentNotes" placeholder="Any additional payment conditions or notes" />
    </div>

    <div class="nav-row">
      <button class="btn btn-secondary" onclick="goTo(5)">&#x2190; Back</button>
      <button class="btn btn-primary" onclick="goTo(7)">Next: Generate &#x2192;</button>
    </div>
  </div>

  <!-- STEP 7: Generate -->
  <div class="card hidden" id="step7">
    <div class="card-title">Generate document</div>
    <div class="card-subtitle">Choose what you'd like to produce. Both use the same inputs you've just filled in.</div>

    <div class="section-head">Case studies</div>
    <p class="text-muted" style="margin-bottom:12px;">Pick up to 3 to show in the proposal.</p>
    <?php if (empty($caseStudies)): ?>
    <div class="cs-empty">No case studies yet. <a href="/CVwebapp/admin/case_studies.php">Add some in the admin.</a></div>
    <?php else: ?>
    <div class="cs-pick-grid" id="csPickGrid">
      <?php foreach ($caseStudies as $cs): ?>
      <div class="cs-pick-card" data-id="<?= (int)$cs['id'] ?>" onclick="toggleCaseStudy(this)">
        <div class="cs-pick-name"><?= htmlspecialchars($cs['name']) ?></div>
        <div class="cs-pick-desc"><?= htmlspecialchars($cs['description']) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="cs-count" id="csCount">0 of 3 selected</div>
    <?php endif; ?>

    <div class="section-head">Message from CV team</div>
    <p class="text-muted" style="margin-bottom:12px;">Editable — appears at the top of the proposal.</p>
    <div class="msg-box">
      <textarea id="msgBody">Hi [first name],

Thanks for the conversation — it's clear you're building something that matters, and we'd love to be part of it.

What we do best is take the marketing off your plate in a way that actually feels like an extension of your team, not an agency relationship.

This proposal outlines what we'd recommend, what's in scope, and what it costs. It's a starting point — if anything needs adjusting, just say so.</textarea>
      <div class="msg-meta">
        <input type="text" id="senderName" placeholder="Sender name" />
        <input type="text" id="senderTitle" placeholder="Sender title" />
        <input type="email" id="senderEmail" placeholder="Sender email" />
      </div>
    </div>

    <div class="section-head">Contract clause tone</div>
    <p class="text-muted" style="margin-bottom:12px;">Controls the &ldquo;Permission to share&rdquo; and IP/methodology clauses in the contract only &mdash; has no effect on the proposal.</p>
    <div class="radio-group" id="clauseModeGroup">
      <label class="radio-pill active" onclick="selectPill(this, 'clauseModeGroup')"><input type="radio" name="clauseMode" value="normal" checked /> Normal</label>
      <label class="radio-pill" onclick="selectPill(this, 'clauseModeGroup')"><input type="radio" name="clauseMode" value="strict" /> Strict</label>
    </div>

    <div class="output-grid">
      <div class="output-card" onclick="selectOutput(this, 'proposal')">
        <div class="out-tag">Send before signing</div>
        <div class="out-title">Proposal</div>
        <div class="out-desc">Warm, conversational. Personal note, recommended engagement, scope, fee, and next steps. No legal language.</div>
        <button class="out-btn" onclick="event.stopPropagation(); selectOutput(this.closest('.output-card'), 'proposal'); generateDocument()">Generate proposal &#x2192;</button>
        <button class="out-btn-secondary" onclick="event.stopPropagation(); selectOutput(this.closest('.output-card'), 'proposal'); saveToDrive('proposal', this)">Save PDF to Drive</button>
        <button class="out-btn-secondary" id="docBtn-proposal" onclick="event.stopPropagation(); selectOutput(this.closest('.output-card'), 'proposal'); saveGoogleDoc('proposal', this)">Save as Google Doc</button>
        <div class="out-hint">PDF = final copy. Saving again replaces the same file.<br>Google Doc = for editing. Every save creates a new Doc.</div>
        <div class="drive-result hidden" id="driveResult-proposal"></div>
        <div class="drive-result hidden" id="docResult-proposal"></div>
      </div>
      <div class="output-card" onclick="selectOutput(this, 'contract')">
        <div class="out-tag">Ready to sign</div>
        <div class="out-title">Contract</div>
        <div class="out-desc">Full legal agreement with all clauses, Annexure A scope, Annexure B fee terms, and Annexure C NDA.</div>
        <button class="out-btn" onclick="event.stopPropagation(); selectOutput(this.closest('.output-card'), 'contract'); generateDocument()">Generate contract &#x2192;</button>
        <button class="out-btn-secondary" onclick="event.stopPropagation(); selectOutput(this.closest('.output-card'), 'contract'); saveToDrive('contract', this)">Save PDF to Drive</button>
        <button class="out-btn-secondary" id="docBtn-contract" onclick="event.stopPropagation(); selectOutput(this.closest('.output-card'), 'contract'); saveGoogleDoc('contract', this)">Save as Google Doc</button>
        <div class="out-hint">PDF = final copy. Saving again replaces the same file.<br>Google Doc = for editing. Every save creates a new Doc.</div>
        <div class="drive-result hidden" id="driveResult-contract"></div>
        <div class="drive-result hidden" id="docResult-contract"></div>
      </div>
    </div>

    <div class="section-head" style="margin-top:28px;">Share this file</div>
    <div id="shareGate" class="share-gate">Save the file at least once before sharing.</div>
    <div id="shareUI" class="hidden">
      <div class="share-list" id="shareList"></div>
      <div class="share-add-row">
        <select id="shareEmail" class="share-select">
          <option value="">Select person to share with...</option>
          <?php foreach ($allUsers as $u): ?>
          <option value="<?= htmlspecialchars($u['email']) ?>"><?= htmlspecialchars($u['name'] ?: $u['email']) ?> &lt;<?= htmlspecialchars($u['email']) ?>&gt;</option>
          <?php endforeach; ?>
        </select>
        <select id="sharePerm" class="share-perm-sel">
          <option value="view">View only</option>
          <option value="edit">Can edit</option>
        </select>
        <button class="share-btn" onclick="addShare()">+ Share</button>
      </div>
    </div>

    <div class="nav-row">
      <button class="btn btn-secondary" onclick="goTo(6)">&#x2190; Back to fee</button>
      <div></div>
    </div>
  </div>

</div>

<footer class="page-footer">CoreVoice &middot; Corebook Consulting Pvt Ltd</footer>

<script src="/CVwebapp/assets/quill.min.js"></script>
<script>
  var currentStep   = 1;
  var selectedEngs   = new Set();
  var ENG_BLOCKED_PAIRS = [['new-gtm', 'gtm-relaunch']];
  var selectedOutput = null;
  var scopeQty       = {};
  var SCOPE_CONTRACT_LABELS = <?= json_encode($scopeContractLabels) ?>;

  function escHtml(s) {
    var d = document.createElement('div');
    d.textContent = s == null ? '' : s;
    return d.innerHTML;
  }

  function scopeContractLabelHtml(item) {
    return SCOPE_CONTRACT_LABELS[item] || escHtml(item);
  }

  function getScopeSelections() {
    function vals(chipsId) {
      return [].slice.call(document.querySelectorAll('#' + chipsId + ' .scope-chip.selected')).map(function(c) { return c.dataset.value; });
    }
    return {
      strategy: vals('strategyChips'),
      content:  vals('contentChips'),
      ops:      vals('opsChips')
    };
  }

  function renderScopeReview() {
    var sel = getScopeSelections();
    var listEl = document.getElementById('scopeQtyList');
    if (annexMode() === 'asis') {
      listEl.innerHTML = '<div class="scope-qty-empty">You are using the client&rsquo;s Annexure A as provided, so there are no per-item quantities to add. Go back to Scope of work to edit the text.</div>';
      renderScopePreviews();
      return;
    }
    var cats = [['strategy', 'Strategy'], ['content', 'Content'], ['ops', 'Marketing ops']];
    listEl.innerHTML = '';
    var any = false;
    cats.forEach(function(pair) {
      var items = sel[pair[0]];
      if (!items.length) return;
      any = true;
      var catHead = document.createElement('div');
      catHead.className = 'scope-qty-cat';
      catHead.textContent = pair[1];
      listEl.appendChild(catHead);
      items.forEach(function(item) {
        var row = document.createElement('div');
        row.className = 'scope-qty-row';
        var label = document.createElement('span');
        label.className = 'scope-qty-label';
        label.textContent = item;
        var input = document.createElement('input');
        input.type = 'text';
        input.className = 'scope-qty-input';
        input.dataset.item = item;
        input.placeholder = 'e.g. 8/month';
        input.value = scopeQty[item] || '';
        input.addEventListener('input', function() { onScopeQtyInput(input); });
        row.appendChild(label);
        row.appendChild(input);
        listEl.appendChild(row);
      });
    });
    if (!any) {
      listEl.innerHTML = '<div class="scope-qty-empty">No scope items selected yet — go back to Scope of work to add some.</div>';
    }
    renderScopePreviews();
  }

  var _scopeQtySaveTimer = null;
  function onScopeQtyInput(input) {
    var item = input.dataset.item;
    var val = input.value.trim();
    if (val) scopeQty[item] = val; else delete scopeQty[item];
    renderScopePreviews();
    clearTimeout(_scopeQtySaveTimer);
    _scopeQtySaveTimer = setTimeout(silentSave, 600);
  }

  function annexMode() {
    var el = document.querySelector('input[name="annexMode"]:checked');
    return el ? el.value : 'build';
  }
  function applyAnnexMode(mode) {
    var asis = mode === 'asis';
    document.getElementById('annexBuildBox').classList.toggle('hidden', asis);
    document.getElementById('annexAsIsBox').classList.toggle('hidden', !asis);
    document.getElementById('objReq').classList.toggle('hidden', asis);
    document.getElementById('objOpt').classList.toggle('hidden', !asis);
    if (asis) ensureRTE(4);
  }
  // The pasted Annexure A, as cleaned up by the editor (empty string when blank).
  function annexAsIsHtml() {
    syncRTE();
    return document.getElementById('annexAsIs').value;
  }

  function renderScopePreviews() {
    if (annexMode() === 'asis') {
      var html = annexAsIsHtml() || '<span class="scope-qty-empty">Nothing pasted yet.</span>';
      document.getElementById('scopePreviewProposal').innerHTML = html;
      document.getElementById('scopePreviewAnnex').innerHTML    = html;
      return;
    }
    var sel = getScopeSelections();
    var cats = [['strategy', 'Strategy'], ['content', 'Content'], ['ops', 'Marketing ops']];
    function qtySuffix(item) {
      return scopeQty[item] ? ' &mdash; ' + escHtml(scopeQty[item]) : '';
    }
    var proposalHtml = '', annexHtml = '';
    cats.forEach(function(pair) {
      var items = sel[pair[0]];
      if (!items.length) return;
      proposalHtml += '<div class="sp-cat">' + pair[1] + '</div><ul>' +
        items.map(function(i) { return '<li>' + escHtml(i) + qtySuffix(i) + '</li>'; }).join('') + '</ul>';
      annexHtml += '<div class="sp-cat">' + pair[1] + '</div><ul>' +
        items.map(function(i) { return '<li>' + scopeContractLabelHtml(i) + qtySuffix(i) + '</li>'; }).join('') + '</ul>';
    });
    document.getElementById('scopePreviewProposal').innerHTML = proposalHtml || '<span class="scope-qty-empty">Nothing selected yet.</span>';
    document.getElementById('scopePreviewAnnex').innerHTML    = annexHtml    || '<span class="scope-qty-empty">Nothing selected yet.</span>';
  }

  function goTo(step) {
    document.getElementById('step' + currentStep).classList.add('hidden');
    document.getElementById('step' + step).classList.remove('hidden');
    document.querySelectorAll('.step-item').forEach(function(item) {
      var s = parseInt(item.dataset.step);
      item.classList.remove('active', 'done');
      if (s < step) item.classList.add('done');
      if (s === step) item.classList.add('active');
    });
    currentStep = step;
    ensureRTE(step);
    window.scrollTo({ top: 0, behavior: 'smooth' });
    silentSave();
    if (step === 5) renderScopeReview();
    if (step === 7) loadShares();
  }

  function engCategoryOf(key) {
    var card = document.querySelector('.eng-card[data-eng="' + key + '"]');
    return card ? card.dataset.category : '';
  }

  function engBlockedPair(keyA, keyB) {
    return ENG_BLOCKED_PAIRS.some(function(pair) {
      return pair.indexOf(keyA) !== -1 && pair.indexOf(keyB) !== -1;
    });
  }

  function clearEngSelection() {
    document.querySelectorAll('.eng-card.selected').forEach(function(c) { c.classList.remove('selected'); });
    selectedEngs.clear();
  }

  function selectEng(card) {
    var key = card.dataset.eng;
    var cat = card.dataset.category;

    if (card.classList.contains('selected')) {
      if (selectedEngs.size === 1) { showToast('At least one engagement type must stay selected'); return; }
      card.classList.remove('selected');
      selectedEngs.delete(key);
      return;
    }

    if (cat === 'Custom') {
      clearEngSelection();
      card.classList.add('selected');
      selectedEngs.add(key);
      return;
    }

    if (selectedEngs.size && Array.from(selectedEngs).some(function(k) { return engCategoryOf(k) === 'Custom'; })) {
      clearEngSelection();
    }

    if (selectedEngs.size === 0) {
      card.classList.add('selected');
      selectedEngs.add(key);
      return;
    }

    if (selectedEngs.size === 1) {
      var existingKey = Array.from(selectedEngs)[0];
      var existingCat = engCategoryOf(existingKey);

      if (engBlockedPair(existingKey, key)) {
        showToast('New product GTM and GTM relaunch cannot be combined');
        return;
      }
      if (existingCat === 'Retainership' && cat === 'Retainership') {
        showToast('Only one retainership type can be selected at a time');
        return;
      }
      var validCombo = (existingCat === 'Retainership' && cat === 'Project') ||
                        (existingCat === 'Project' && cat === 'Retainership') ||
                        (existingCat === 'Project' && cat === 'Project');
      if (!validCombo) {
        showToast('That combination is not allowed');
        return;
      }

      card.classList.add('selected');
      selectedEngs.add(key);
      return;
    }

    showToast('You can select at most 2 engagement types — deselect one first');
  }

  function selectOutput(card, type) {
    document.querySelectorAll('.output-card').forEach(function(c) { c.classList.remove('selected'); });
    card.classList.add('selected');
    selectedOutput = type;
  }

  function selectPill(pill, groupId) {
    document.getElementById(groupId).querySelectorAll('.radio-pill').forEach(function(p) { p.classList.remove('active'); });
    pill.classList.add('active');
  }

  function showFeeFields(type) {
    ['retainerFields', 'fixedFields', 'milestoneFields'].forEach(function(id) {
      document.getElementById(id).classList.add('hidden');
    });
    document.getElementById(type + 'Fields').classList.remove('hidden');
  }

  function setPill(radioName, value) {
    var radio = document.querySelector('input[name="' + radioName + '"][value="' + value + '"]');
    if (!radio) return;
    radio.checked = true;
    var pill  = radio.closest('.radio-pill');
    var group = pill.parentElement;
    group.querySelectorAll('.radio-pill').forEach(function(p) { p.classList.remove('active'); });
    pill.classList.add('active');
  }

  function fillSampleData() {
    document.getElementById('companyName').value    = 'Nexora Health Technologies Pvt Ltd';
    document.getElementById('companyType').value    = 'Private Limited';
    document.getElementById('cin').value            = 'U85110KA2021PTC234567';
    document.getElementById('gst').value            = '29AACCN1234M1Z5';
    document.getElementById('address').value        = '42, HSR Layout Sector 6, Bengaluru, Karnataka 560102';
    document.getElementById('signatoryName').value  = 'Priya Venkataraman';
    document.getElementById('designation').value    = 'Co-Founder & CEO';
    document.getElementById('signatoryEmail').value = 'priya@nexorahealth.in';
    document.getElementById('agreementDate').value  = '2026-06-01';
    document.getElementById('bizDescription').value = 'builds AI-powered wellness programs for enterprise HR teams';

    setRTE('clientSaid',
      '<p>We\'ve been growing steadily but our marketing is entirely word-of-mouth. ' +
      'The founding team is spending too much time on content and we need someone to take it off our plate. ' +
      'We have a real product and real customers — we just need the world to know about it.</p>');
    ['Founding team doing marketing',
     'Post-fundraise, need to scale growth',
     'Long sales cycle, need consistent engagement',
     'Want to own category narrative'
    ].forEach(function(val) {
      var chip = document.querySelector('#briefSalesChips .scope-chip[data-value="' + val + '"],' +
        '#briefMessagingChips .scope-chip[data-value="' + val + '"],' +
        '#briefMktStrategyChips .scope-chip[data-value="' + val + '"],' +
        '#briefStructureChips .scope-chip[data-value="' + val + '"],' +
        '#briefEngagementChips .scope-chip[data-value="' + val + '"]');
      if (chip) chip.classList.add('selected');
    });

    var engCard = document.querySelector('[data-eng="full-retainer"]');
    if (engCard) selectEng(engCard);
    document.getElementById('duration').value      = '6 months';
    document.getElementById('effectiveDate').value = '2026-06-15';

    setRTE('objective',
      '<p>Build Nexora\'s marketing function from scratch — establish clear positioning, ' +
      'drive awareness among enterprise HR buyers, and create a consistent content engine ' +
      'that generates inbound leads over the next two quarters.</p>');
    addScopeItem('strategyChips', 'strategy', { value: 'Quarterly brand health audit', focus: function() {} });
    document.getElementById('additionalScope').value = 'Paid media execution deferred to month 3 pending creative readiness.';
    setPill('cadence', 'monthly');

    setPill('currency', 'INR');
    setPill('feeType', 'retainer');
    showFeeFields('retainer');
    document.getElementById('monthlyFee').value       = '225000';
    document.getElementById('retainerDuration').value = '6 months';
    setPill('retainerTerms', 'Net 15');
    setPill('milestoneTerms', 'Net 15');
    setPill('expenses', 'preapproved');
    document.getElementById('paymentNotes').value = 'First invoice raised on 1 June 2026 upon contract signing.';

    document.getElementById('msgBody').value =
      'Hi Priya,\n\nThanks for the conversation — it\'s clear you\'re building something that matters, ' +
      'and we\'d love to be part of it.\n\nWhat we do best is take the marketing off your plate in a way ' +
      'that actually feels like an extension of your team, not an agency relationship.\n\nThis proposal outlines ' +
      'what we\'d recommend, what\'s in scope, and what it costs. It\'s a starting point — ' +
      'if anything needs adjusting, just say so.';
    document.getElementById('senderName').value  = 'Amrut Shastri';
    document.getElementById('senderTitle').value = 'Founder, CoreVoice';
    document.getElementById('senderEmail').value = 'amrut@corevoice.in';
  }

  /* Case study picker */
  function toggleCaseStudy(card) {
    var grid = document.getElementById('csPickGrid');
    if (!grid) return;
    var selected = grid.querySelectorAll('.cs-pick-card.selected');
    if (card.classList.contains('selected')) {
      card.classList.remove('selected');
    } else {
      if (selected.length >= 3) return;
      card.classList.add('selected');
    }
    var now = grid.querySelectorAll('.cs-pick-card.selected').length;
    document.getElementById('csCount').textContent = now + ' of 3 selected';
    grid.querySelectorAll('.cs-pick-card:not(.selected)').forEach(function(c) {
      c.classList.toggle('disabled', now >= 3);
    });
  }

  /* Scope chips */
  function toggleScopeChip(chip) {
    chip.classList.toggle('selected');
  }

  function addScopeItem(chipsId, section, input) {
    var val = (typeof input === 'object') ? input.value.trim() : String(input).trim();
    if (!val) return;
    var chips = document.getElementById(chipsId);
    if ([].slice.call(chips.querySelectorAll('.custom')).some(function(c) { return c.dataset.value === val; })) return;
    var chip = document.createElement('span');
    chip.className = 'scope-chip selected custom';
    chip.dataset.section = section;
    chip.dataset.value = val;
    var rm = document.createElement('span');
    rm.className = 'chip-remove';
    rm.textContent = ' x';
    rm.onclick = function(e) { e.stopPropagation(); chip.remove(); };
    chip.appendChild(document.createTextNode(val));
    chip.appendChild(rm);
    chips.appendChild(chip);
    if (typeof input === 'object' && 'value' in input) { input.value = ''; if (input.focus) input.focus(); }
  }

  /* Draft save / load */
  var _urlId = parseInt(new URLSearchParams(window.location.search).get('id')) || null;
  var currentDraftId  = _urlId;
  var driveFileIds = { proposal: null, contract: null };
  var docVersions  = { proposal: [], contract: [] };   // Google Docs saved so far, oldest first
  var docFormatNote = { proposal: '', contract: '' };   // set when the last Doc could not get page breaks / legal numbering
  var _restoringDraft = false;
  var _viewOnly       = <?= $pageViewOnly ? 'true' : 'false' ?>;

  function setHeaderFileName(name) {
    var el = document.getElementById('headerFileName');
    if (el) el.textContent = name ? '— ' + name : '';
  }

  function setViewOnly(on) {
    _viewOnly = on;
    var btn = document.getElementById('saveBtn');
    var banner = document.getElementById('viewOnlyBanner');
    if (btn) { btn.disabled = on; btn.style.opacity = on ? '.4' : ''; btn.title = on ? 'View only' : ''; }
    if (banner) banner.style.display = on ? 'block' : 'none';
    // disable / re-enable all form inputs
    document.querySelectorAll('.card input, .card textarea, .card select, .card .scope-chip, .card .eng-card, .card .cs-pick-card, .card .radio-pill').forEach(function(el) {
      if (on) { el.setAttribute('disabled', ''); el.style.pointerEvents = 'none'; }
      else    { el.removeAttribute('disabled'); el.style.pointerEvents = ''; }
    });
  }

  function collectFormData() {
    syncRTE();
    var d = {};
    ['companyName','companyType','cin','gst','address','signatoryName','designation',
     'signatoryEmail','agreementDate','bizDescription','clientSaid','duration',
     'effectiveDate','objective','annexAsIs','additionalScope','monthlyFee',
     'retainerDuration','totalFee','fixedAdvance',
     'msAdvanceAmt','msM1Desc','msM1Amt','msM2Desc','msM2Amt','msM3Desc','msM3Amt','msCompDesc','msCompAmt',
     'paymentNotes',
     'msgBody','senderName','senderTitle','senderEmail'].forEach(function(id) {
      var el = document.getElementById(id);
      if (el) d[id] = el.value;
    });
    d.annexMode = annexMode();
    var BRIEF_CHIP_MAP = [
      ['briefSalesChips','sales'],['briefMessagingChips','messaging'],
      ['briefMktStrategyChips','mkt_strategy'],['briefStructureChips','structure'],
      ['briefEngagementChips','engagement']
    ];
    d.triggers = [];
    BRIEF_CHIP_MAP.forEach(function(pair) {
      var container = document.getElementById(pair[0]);
      if (!container) return;
      [].slice.call(container.querySelectorAll('.scope-chip.selected:not(.custom)')).forEach(function(chip) { d.triggers.push(chip.dataset.value); });
      d['customBrief_' + pair[1]] = [].slice.call(container.querySelectorAll('.scope-chip.custom')).map(function(c) { return c.dataset.value; });
    });
    d.scope    = [].slice.call(document.querySelectorAll('#strategyChips .scope-chip.selected:not(.custom),#contentChips .scope-chip.selected:not(.custom),#opsChips .scope-chip.selected:not(.custom)')).map(function(e) { return e.dataset.value; });
    d.customStrategyItems = [].slice.call(document.querySelectorAll('#strategyChips .scope-chip.custom')).map(function(e) { return e.dataset.value; });
    d.customContentItems  = [].slice.call(document.querySelectorAll('#contentChips .scope-chip.custom')).map(function(e) { return e.dataset.value; });
    d.customOpsItems      = [].slice.call(document.querySelectorAll('#opsChips .scope-chip.custom')).map(function(e) { return e.dataset.value; });
    d.scopeQty = scopeQty;
    d.engagementTypes = Array.from(selectedEngs);
    ['currency','feeType','cadence','retainerTerms','fixedTerms','milestoneTerms','expenses','clauseMode'].forEach(function(name) {
      var el = document.querySelector('input[name="' + name + '"]:checked');
      d[name] = el ? el.value : '';
    });
    var csGrid = document.getElementById('csPickGrid');
    d.caseStudyIds = csGrid
      ? [].slice.call(csGrid.querySelectorAll('.cs-pick-card.selected')).map(function(c) { return parseInt(c.dataset.id); })
      : [];
    return d;
  }

  function restoreFormData(d) {
    ['companyName','companyType','cin','gst','address','signatoryName','designation',
     'signatoryEmail','agreementDate','bizDescription','clientSaid','duration',
     'effectiveDate','objective','annexAsIs','additionalScope','monthlyFee',
     'retainerDuration','totalFee','fixedAdvance',
     'msAdvanceAmt','msM1Desc','msM1Amt','msM2Desc','msM2Amt','msM3Desc','msM3Amt','msCompDesc','msCompAmt',
     'paymentNotes',
     'msgBody','senderName','senderTitle','senderEmail'].forEach(function(id) {
      var el = document.getElementById(id);
      if (el && d[id] !== undefined) el.value = d[id];
    });
    var BRIEF_CHIP_MAP = [
      ['briefSalesChips','sales'],['briefMessagingChips','messaging'],
      ['briefMktStrategyChips','mkt_strategy'],['briefStructureChips','structure'],
      ['briefEngagementChips','engagement']
    ];
    BRIEF_CHIP_MAP.forEach(function(pair) {
      var chipsId = pair[0], sec = pair[1];
      var container = document.getElementById(chipsId);
      if (!container) return;
      container.querySelectorAll('.scope-chip:not(.custom)').forEach(function(chip) {
        chip.classList.toggle('selected', (d.triggers || []).indexOf(chip.dataset.value) !== -1);
      });
      (d['customBrief_' + sec] || []).forEach(function(val) { if (val) addScopeItem(chipsId, sec, {value: val, focus: function(){}}); });
    });
    var restoreEngTypes = (d.engagementTypes && d.engagementTypes.length) ? d.engagementTypes
                        : (d.engagementType ? [d.engagementType] : []);
    if (restoreEngTypes.length) {
      clearEngSelection();
      restoreEngTypes.forEach(function(key) {
        var card = document.querySelector('.eng-card[data-eng="' + key + '"]');
        if (card) selectEng(card);
      });
    }
    setRTE('clientSaid', d.clientSaid || '');
    setRTE('objective',  d.objective  || '');
    setRTE('annexAsIs',  d.annexAsIs  || '');
    setPill('annexMode', d.annexMode === 'asis' ? 'asis' : 'build');
    applyAnnexMode(d.annexMode === 'asis' ? 'asis' : 'build');
    document.querySelectorAll('#strategyChips .scope-chip:not(.custom),#contentChips .scope-chip:not(.custom),#opsChips .scope-chip:not(.custom)').forEach(function(chip) {
      chip.classList.toggle('selected', (d.scope || []).indexOf(chip.dataset.value) !== -1);
    });
    [['strategy','strategyChips'],['content','contentChips'],['ops','opsChips']].forEach(function(pair) {
      var section = pair[0], chipsId = pair[1];
      var key = 'custom' + section.charAt(0).toUpperCase() + section.slice(1) + 'Items';
      (d[key] || []).forEach(function(val) { if (val) addScopeItem(chipsId, section, {value: val, focus: function(){}}); });
    });
    scopeQty = (d.scopeQty && !Array.isArray(d.scopeQty)) ? d.scopeQty : {};
    if (d.currency)      setPill('currency', d.currency);
    if (d.feeType)     { setPill('feeType', d.feeType); showFeeFields(d.feeType); }
    if (d.cadence)       setPill('cadence', d.cadence);
    if (d.retainerTerms) setPill('retainerTerms', d.retainerTerms);
    if (d.milestoneTerms) setPill('milestoneTerms', d.milestoneTerms);
    if (d.fixedTerms)    setPill('fixedTerms', d.fixedTerms);
    if (d.clauseMode)    setPill('clauseMode', d.clauseMode);
    if (d.expenses)      setPill('expenses', d.expenses);
    var csGrid = document.getElementById('csPickGrid');
    if (csGrid && Array.isArray(d.caseStudyIds)) {
      csGrid.querySelectorAll('.cs-pick-card').forEach(function(c) {
        c.classList.remove('selected', 'disabled');
      });
      d.caseStudyIds.forEach(function(id) {
        var c = csGrid.querySelector('[data-id="' + id + '"]');
        if (c) c.classList.add('selected');
      });
      var count = csGrid.querySelectorAll('.cs-pick-card.selected').length;
      document.getElementById('csCount').textContent = count + ' of 3 selected';
      csGrid.querySelectorAll('.cs-pick-card:not(.selected)').forEach(function(c) {
        c.classList.toggle('disabled', count >= 3);
      });
    }
    goTo(1);
  }

  async function silentSave() {
    if (_restoringDraft || _viewOnly) return;
    var data = collectFormData();
    var name = (data.companyName || '').trim();
    // Don't create a new record until the user has entered a company name
    if (!name && !currentDraftId) return;
    name = name || 'Untitled';
    try {
      var res = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save', id: currentDraftId, name: name, data: data})
      });
      var json = await res.json();
      if (json.ok && json.id) {
        currentDraftId = json.id;
        history.replaceState({}, '', '?id=' + json.id);
        setHeaderFileName(name);
      }
    } catch(e) {}
  }

  async function saveDraft() {
    if (_viewOnly) { showToast('View only — cannot save'); return; }
    var data = collectFormData();
    var name = (data.companyName || '').trim() || ('Draft ' + new Date().toLocaleDateString('en-IN'));
    try {
      var res = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'save', id: currentDraftId, name: name, data: data})
      });
      var json = await res.json();
      if (json.ok) { currentDraftId = json.id; history.replaceState({}, '', '?id=' + json.id); setHeaderFileName(name); showToast('Saved'); }
      else showToast('Save failed');
    } catch(e) { showToast('Save failed'); }
  }

  async function openDraftsPanel() {
    document.getElementById('draftsOverlay').classList.remove('hidden');
    var list = document.getElementById('draftsList');
    list.innerHTML = '<div class="drafts-empty">Loading...</div>';
    try {
      var rows = await fetch('/CVwebapp/api/contracts.php').then(function(r) { return r.json(); });
      if (!Array.isArray(rows) || !rows.length) {
        list.innerHTML = '<div class="drafts-empty">No files saved yet.<br>Hit Save to save your current entries.</div>';
        return;
      }
      list.innerHTML = rows.map(function(r) {
        var dt = new Date(r.updated_at).toLocaleString('en-IN', {dateStyle: 'medium', timeStyle: 'short'});
        return '<div class="draft-item" onclick="loadDraft(' + r.id + ')">' +
          '<div class="draft-item-info">' +
          '<div class="draft-item-name">' + (r.name || 'Untitled') + '</div>' +
          '<div class="draft-item-date">' + dt + '</div>' +
          '</div>' +
          '<button class="draft-delete" title="Delete" onclick="event.stopPropagation();deleteDraft(' + r.id + ',this)">&#x2715;</button>' +
          '</div>';
      }).join('');
    } catch(e) { list.innerHTML = '<div class="drafts-empty">Failed to load files.</div>'; }
  }

  function closeDraftsPanel() {
    document.getElementById('draftsOverlay').classList.add('hidden');
  }

  async function loadDraft(id) {
    try {
      var res = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'load', id: id})
      });
      var json = await res.json();
      if (!json.ok) { showToast('Failed to load'); return; }
      currentDraftId = json.contract.id;
      history.replaceState({}, '', '?id=' + json.contract.id);
      setViewOnly(json.contract.my_permission === 'view');
      setHeaderFileName(json.contract.name);
      _restoringDraft = true;
      restoreFormData(json.contract.data);
      _restoringDraft = false;
      showDriveResult('proposal', json.contract.drive_url_proposal);
      showDriveResult('contract', json.contract.drive_url_contract);
      driveFileIds.proposal = json.contract.drive_file_id_proposal || null;
      driveFileIds.contract = json.contract.drive_file_id_contract || null;
      docVersions.proposal  = json.contract.docs_proposal || [];
      docVersions.contract  = json.contract.docs_contract || [];
      showDocResult('proposal'); showDocResult('contract');
      closeDraftsPanel();
      showToast('Loaded');
    } catch(e) { showToast('Failed to load'); }
  }

  async function deleteDraft(id, btn) {
    if (!confirm('Delete this file?')) return;
    try {
      var res = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'delete', id: id})
      });
      var json = await res.json();
      if (json.ok) {
        btn.closest('.draft-item').remove();
        if (!document.querySelector('.draft-item')) {
          document.getElementById('draftsList').innerHTML = '<div class="drafts-empty">No files saved yet.</div>';
        }
        if (currentDraftId === id) currentDraftId = null;
      }
    } catch(e) { showToast('Delete failed'); }
  }

  function copyProspectQuestions() {
    var lines = [
      'Hi, to get the agreement ready on our end, could you share the following details?',
      '',
      '1. Company legal name',
      '2. CIN / Registration number',
      '3. GST number',
      '4. Registered address',
      '5. Signatory name',
      '6. Designation',
      '7. Signatory email',
      '',
      'Thanks!'
    ];
    var text = lines.join('\n');
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function() { showToast('Copied — paste into WhatsApp'); },
        function() { showToast('Copy failed — select and copy manually'); });
    } else {
      showToast('Clipboard not available in this browser');
    }
  }

  function showToast(msg) {
    var t = document.getElementById('toast');
    t.textContent = msg;
    t.classList.add('show');
    setTimeout(function() { t.classList.remove('show'); }, 2200);
  }

  function buildContractFields(outputType) {
    var fields = [];
    function add(name, value) { fields.push([name, value || '']); }
    function radio(name) {
      var el = document.querySelector('input[name="' + name + '"]:checked');
      return el ? el.value : '';
    }

    add('companyName',    document.getElementById('companyName').value);
    add('companyType',    document.getElementById('companyType').value);
    add('cin',            document.getElementById('cin').value);
    add('gst',            document.getElementById('gst').value);
    add('address',        document.getElementById('address').value);
    add('signatoryName',  document.getElementById('signatoryName').value);
    add('designation',    document.getElementById('designation').value);
    add('signatoryEmail', document.getElementById('signatoryEmail').value);
    add('agreementDate',  document.getElementById('agreementDate').value);
    add('bizDescription', document.getElementById('bizDescription').value);
    add('clientSaid',     document.getElementById('clientSaid').value);
    ['briefSalesChips','briefMessagingChips','briefMktStrategyChips','briefStructureChips','briefEngagementChips'].forEach(function(id) {
      var container = document.getElementById(id);
      if (!container) return;
      container.querySelectorAll('.scope-chip.selected').forEach(function(chip) { add('triggers[]', chip.dataset.value); });
    });
    Array.from(selectedEngs).forEach(function(key) { add('engagementTypes[]', key); });
    add('duration',       document.getElementById('duration').value);
    add('effectiveDate',  document.getElementById('effectiveDate').value);
    add('objective',      document.getElementById('objective').value);
    add('annexMode',      annexMode());
    add('annexAsIs',      document.getElementById('annexAsIs').value);
    add('additionalScope',document.getElementById('additionalScope').value);
    document.querySelectorAll('#strategyChips .scope-chip.selected').forEach(function(chip) { add('scope_strategy[]', chip.dataset.value); });
    document.querySelectorAll('#contentChips .scope-chip.selected').forEach(function(chip) { add('scope_content[]', chip.dataset.value); });
    document.querySelectorAll('#opsChips .scope-chip.selected').forEach(function(chip) { add('scope_ops[]', chip.dataset.value); });
    add('scope_qty', JSON.stringify(scopeQty));
    add('cadence',           radio('cadence'));
    add('currency',          radio('currency') || 'INR');
    add('feeType',           radio('feeType'));
    add('monthlyFee',        document.getElementById('monthlyFee').value);
    add('retainerDuration',  document.getElementById('retainerDuration').value);
    add('paymentTerms',      radio('retainerTerms'));
    add('totalFee',          document.getElementById('totalFee').value);
    add('fixedAdvance',      document.getElementById('fixedAdvance').value);
    add('fixedPaymentTerms', radio('fixedTerms'));
    add('msAdvanceAmt',      document.getElementById('msAdvanceAmt').value);
    add('msM1Desc',          document.getElementById('msM1Desc').value);
    add('msM1Amt',           document.getElementById('msM1Amt').value);
    add('msM2Desc',          document.getElementById('msM2Desc').value);
    add('msM2Amt',           document.getElementById('msM2Amt').value);
    add('msM3Desc',          document.getElementById('msM3Desc').value);
    add('msM3Amt',           document.getElementById('msM3Amt').value);
    add('msCompDesc',        document.getElementById('msCompDesc').value);
    add('msCompAmt',         document.getElementById('msCompAmt').value);
    add('milestonePaymentTerms', radio('milestoneTerms'));
    add('expenses',          radio('expenses'));
    add('paymentNotes',      document.getElementById('paymentNotes').value);
    add('clauseMode',        radio('clauseMode') || 'normal');
    add('outputType',        outputType);
    var csGrid = document.getElementById('csPickGrid');
    if (csGrid) {
      csGrid.querySelectorAll('.cs-pick-card.selected').forEach(function(c) { add('case_study_ids[]', c.dataset.id); });
    }
    add('msgBody',           document.getElementById('msgBody').value);
    add('senderName',        document.getElementById('senderName').value);
    add('senderTitle',       document.getElementById('senderTitle').value);
    add('senderEmail',       document.getElementById('senderEmail').value);

    return fields;
  }

  function generateDocument() {
    if (!selectedOutput) { alert('Please select a document type — Proposal or Contract.'); return; }
    syncRTE();
    if (annexMode() === 'asis' && !document.getElementById('annexAsIs').value) { alert("You chose to use the client's Annexure A as provided, but nothing is pasted yet. Add it on the Scope of work step."); return; }
    var fields = buildContractFields(selectedOutput);
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = '/CVwebapp/contract_builder/generate.php';
    form.target = '_blank';
    fields.forEach(function(pair) {
      var input = document.createElement('input');
      input.type = 'hidden'; input.name = pair[0]; input.value = pair[1];
      form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
  }

  function showDriveResult(outputType, url) {
    var el = document.getElementById('driveResult-' + outputType);
    if (!el) return;
    if (url) {
      el.innerHTML = 'PDF saved to Drive — <a href="' + escHtml(url) + '" target="_blank" rel="noopener">open file</a>'
        + '<span class="drive-result-note">Saving the PDF again replaces this file. The link stays the same.</span>';
      el.classList.remove('hidden');
      el.classList.remove('error');
    } else {
      el.classList.add('hidden');
    }
  }

  async function saveToDrive(outputType, btn) {
    syncRTE();
    if (annexMode() === 'asis' && !document.getElementById('annexAsIs').value) { alert("You chose to use the client's Annexure A as provided, but nothing is pasted yet. Add it on the Scope of work step."); return; }
    if (!currentDraftId) { await silentSave(); }
    var fields = buildContractFields(outputType);
    var params = new URLSearchParams();
    fields.forEach(function(pair) { params.append(pair[0], pair[1]); });
    if (driveFileIds[outputType]) { params.append('driveFileId', driveFileIds[outputType]); }

    var resultEl = document.getElementById('driveResult-' + outputType);
    var origLabel = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Saving…';
    if (resultEl) { resultEl.classList.add('hidden'); resultEl.classList.remove('error'); }

    try {
      var res = await fetch('/CVwebapp/contract_builder/save_to_drive.php', { method: 'POST', body: params });
      var data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || 'Upload failed');
      showDriveResult(outputType, data.webViewLink);
      driveFileIds[outputType] = data.fileId || null;
      if (currentDraftId) {
        fetch('/CVwebapp/api/contracts.php', {
          method: 'POST', headers: {'Content-Type': 'application/json'},
          body: JSON.stringify({action: 'save_drive_url', id: currentDraftId, output_type: outputType, url: data.webViewLink, file_id: data.fileId})
        }).catch(function(){});
      }
      showToast('Saved PDF to Drive');
    } catch (e) {
      if (resultEl) {
        resultEl.textContent = 'Could not save the PDF to Drive: ' + e.message;
        resultEl.classList.remove('hidden');
        resultEl.classList.add('error');
      }
      showToast('Save to Drive failed');
    } finally {
      btn.disabled = false;
      btn.textContent = origLabel;
    }
  }

  // "14 Dec, 3:42 pm" from the server's "2026-12-14 15:42:10" (Indian time).
  function docStamp(t) {
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(String(t || ''));
    if (!m) return '';
    var mon = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][+m[2] - 1];
    var h = +m[4];
    return (+m[3]) + ' ' + mon + ', ' + (h % 12 || 12) + ':' + m[5] + ' ' + (h >= 12 ? 'pm' : 'am');
  }

  function showDocResult(outputType) {
    var el  = document.getElementById('docResult-' + outputType);
    var btn = document.getElementById('docBtn-' + outputType);
    var list = docVersions[outputType] || [];
    if (!el) return;
    el.classList.remove('error');
    if (!list.length) {
      el.classList.add('hidden');
      if (btn) btn.textContent = 'Save as Google Doc';
      return;
    }
    var last = list[list.length - 1];
    var html = 'Google Doc v' + last.v + ' created &mdash; <a href="' + escHtml(last.url || '#') + '" target="_blank" rel="noopener">open doc</a>'
      + (last.at ? ' &middot; ' + escHtml(docStamp(last.at)) : '')
      + '<span class="drive-result-note">Every save creates a new Doc, so earlier versions and any edits made in them are kept.</span>';
    if (list.length > 1) {
      html += '<span class="drive-result-note">Earlier: ' + list.slice(0, -1).reverse().map(function(v) {
        return '<a href="' + escHtml(v.url || '#') + '" target="_blank" rel="noopener">v' + v.v + '</a>' + (v.at ? ' (' + escHtml(docStamp(v.at)) + ')' : '');
      }).join(' &middot; ') + '</span>';
    }
    if (docFormatNote[outputType]) html += '<span class="drive-result-note">' + escHtml(docFormatNote[outputType]) + '</span>';
    el.innerHTML = html;
    el.classList.remove('hidden');
    if (btn) btn.textContent = 'Save as v' + (last.v + 1) + ' (Google Doc)';
  }

  async function saveGoogleDoc(outputType, btn) {
    syncRTE();
    if (annexMode() === 'asis' && !document.getElementById('annexAsIs').value) { alert("You chose to use the client's Annexure A as provided, but nothing is pasted yet. Add it on the Scope of work step."); return; }
    if (!currentDraftId) { await silentSave(); }
    var fields = buildContractFields(outputType);
    var params = new URLSearchParams();
    fields.forEach(function(pair) { params.append(pair[0], pair[1]); });
    params.append('driveFormat', 'gdoc');
    if (currentDraftId) params.append('draftId', currentDraftId);

    var resultEl = document.getElementById('docResult-' + outputType);
    btn.disabled = true;
    btn.textContent = 'Creating…';
    if (resultEl) { resultEl.classList.add('hidden'); resultEl.classList.remove('error'); }

    try {
      var res = await fetch('/CVwebapp/contract_builder/save_to_drive.php', { method: 'POST', body: params });
      var data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || 'Upload failed');
      docVersions[outputType] = data.versions || [];
      docFormatNote[outputType] = '';
      if (data.formatted === false) {
        docFormatNote[outputType] = /not enabled/i.test(data.formatError || '')
          ? "Page breaks and legal numbering weren't applied: the Google Docs API isn't switched on for your Google project yet, so clause numbers are plain text."
          : "Page breaks and legal numbering weren't applied (" + (data.formatError || 'unknown reason') + ').';
      }
      showDocResult(outputType);
      showToast('Created Google Doc v' + data.version);
    } catch (e) {
      if (resultEl) {
        resultEl.textContent = 'Could not save the Google Doc: ' + e.message + '. Nothing was changed in Drive.';
        resultEl.classList.remove('hidden');
        resultEl.classList.add('error');
      }
      showToast('Google Doc failed');
      var last = (docVersions[outputType] || []).slice(-1)[0];
      btn.textContent = last ? 'Save as v' + (last.v + 1) + ' (Google Doc)' : 'Save as Google Doc';
    } finally {
      btn.disabled = false;
    }
  }

  /* Rich text editors (lazy) */
  var quillClientSaid = null, quillObjective = null, quillAnnexAsIs = null;
  var _rteQueue = {};
  var _RTE_TOOLBAR = [['bold', 'italic'], [{ list: 'bullet' }, { list: 'ordered' }]];
  // The pasted Annexure A keeps more formatting than the other boxes.
  var _RTE_TOOLBAR_ANNEX = [[{ header: [1, 2, 3, false] }], ['bold', 'italic', 'underline'],
    [{ list: 'ordered' }, { list: 'bullet' }], [{ indent: '-1' }, { indent: '+1' }], ['link'], ['clean']];

  function ensureRTE(step) {
    if (typeof Quill === 'undefined') return;
    try {
      if (step === 2 && !quillClientSaid) {
        quillClientSaid = new Quill('#clientSaidWrap', {
          theme: 'snow',
          placeholder: "A few lines is fine. This will appear in the proposal under 'What we heard from you.'",
          modules: { toolbar: _RTE_TOOLBAR }
        });
        quillClientSaid.on('text-change', syncRTE);
        if ('clientSaid' in _rteQueue) { _applyRTE(quillClientSaid, 'clientSaid', _rteQueue.clientSaid); delete _rteQueue.clientSaid; }
      }
      if (step === 4 && !quillObjective) {
        quillObjective = new Quill('#objectiveWrap', {
          theme: 'snow',
          placeholder: 'What does the client want to achieve?',
          modules: { toolbar: _RTE_TOOLBAR }
        });
        quillObjective.on('text-change', syncRTE);
        if ('objective' in _rteQueue) { _applyRTE(quillObjective, 'objective', _rteQueue.objective); delete _rteQueue.objective; }
      }
      if (step === 4 && !quillAnnexAsIs) {
        quillAnnexAsIs = new Quill('#annexAsIsWrap', {
          theme: 'snow',
          placeholder: "Paste the client's Annexure A here.",
          modules: { toolbar: _RTE_TOOLBAR_ANNEX }
        });
        quillAnnexAsIs.on('text-change', syncRTE);
        if ('annexAsIs' in _rteQueue) { _applyRTE(quillAnnexAsIs, 'annexAsIs', _rteQueue.annexAsIs); delete _rteQueue.annexAsIs; }
      }
    } catch(e) { console.warn('Quill init failed:', e); }
  }

  function _applyRTE(quill, hiddenId, html) {
    if (!html) { quill.setContents([]); return; }
    if (hiddenId === 'annexAsIs') {
      // Let the editor parse the HTML itself so only content it understands gets in.
      quill.setContents(quill.clipboard.convert(html));
      syncRTE();
      return;
    }
    if (!/<[a-z]/i.test(html)) {
      quill.root.innerHTML = html.split('\n').map(function(l) { return '<p>' + (l || '<br>') + '</p>'; }).join('');
    } else {
      quill.root.innerHTML = html;
    }
    syncRTE();
  }

  function syncRTE() {
    var empty = '<p><br></p>';
    if (quillClientSaid) document.getElementById('clientSaid').value = quillClientSaid.root.innerHTML === empty ? '' : quillClientSaid.root.innerHTML;
    if (quillObjective)  document.getElementById('objective').value  = quillObjective.root.innerHTML  === empty ? '' : quillObjective.root.innerHTML;
    if (quillAnnexAsIs)  document.getElementById('annexAsIs').value  = quillAnnexAsIs.root.innerHTML  === empty ? '' : quillAnnexAsIs.root.innerHTML;
  }

  function setRTE(key, html) {
    var quill = key === 'clientSaid' ? quillClientSaid : (key === 'annexAsIs' ? quillAnnexAsIs : quillObjective);
    if (quill) {
      _applyRTE(quill, key, html);
    } else {
      _rteQueue[key] = html || '';
      document.getElementById(key).value = html || '';
    }
  }

  // Auto-load draft on page open when ?id= is in the URL
  if (_urlId) {
    (async function() {
      try {
        var res = await fetch('/CVwebapp/api/contracts.php', {
          method: 'POST', headers: {'Content-Type': 'application/json'},
          body: JSON.stringify({action: 'load', id: _urlId})
        });
        var json = await res.json();
        if (json.ok) {
          setViewOnly(json.contract.my_permission === 'view');
          setHeaderFileName(json.contract.name);
          _restoringDraft = true;
          restoreFormData(json.contract.data);
          _restoringDraft = false;
          showDriveResult('proposal', json.contract.drive_url_proposal);
          showDriveResult('contract', json.contract.drive_url_contract);
          driveFileIds.proposal = json.contract.drive_file_id_proposal || null;
          driveFileIds.contract = json.contract.drive_file_id_contract || null;
          docVersions.proposal  = json.contract.docs_proposal || [];
          docVersions.contract  = json.contract.docs_contract || [];
          showDocResult('proposal'); showDocResult('contract');
        } else {
          history.replaceState({}, '', window.location.pathname);
          currentDraftId = null;
        }
      } catch(e) {}
    })();
  }

  // ── Sharing ─────────────────────────────────────────────
  async function loadShares() {
    var gate = document.getElementById('shareGate');
    var ui   = document.getElementById('shareUI');
    if (!currentDraftId) {
      gate.classList.remove('hidden');
      ui.classList.add('hidden');
      return;
    }
    gate.classList.add('hidden');
    ui.classList.remove('hidden');
    try {
      var res  = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'get_shares', contract_id: currentDraftId})
      });
      var json = await res.json();
      if (!json.ok) return;
      renderShares(json.shares);
    } catch(e) {}
  }

  function renderShares(shares) {
    var list = document.getElementById('shareList');
    if (!shares.length) {
      list.innerHTML = '<div class="share-empty">No one else has access yet.</div>';
      return;
    }
    list.innerHTML = shares.map(function(s) {
      var label = (s.name || s.shared_with_email);
      var addr  = s.name ? ' <span class="share-addr">&lt;' + escHTML(s.shared_with_email) + '&gt;</span>' : '';
      var tag   = s.permission === 'edit'
        ? '<span class="share-perm-tag edit">Can edit</span>'
        : '<span class="share-perm-tag">View only</span>';
      return '<div class="share-row">' +
        '<div class="share-who">' + escHTML(label) + addr + '</div>' +
        tag +
        '<button class="share-remove" onclick="removeShare(\'' + escHTML(s.shared_with_email) + '\')" title="Remove">&#x2715;</button>' +
        '</div>';
    }).join('');
  }

  async function addShare() {
    var email = document.getElementById('shareEmail').value;
    var perm  = document.getElementById('sharePerm').value;
    if (!email) { showToast('Select a person first'); return; }
    try {
      var res  = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'share', contract_id: currentDraftId, shared_with_email: email, permission: perm})
      });
      if (res.status === 401) { showToast('Session expired — please reload the page'); return; }
      var json = await res.json();
      if (json.ok) {
        document.getElementById('shareEmail').value = '';
        loadShares();
        showToast('Shared');
      } else { showToast(json.error || 'Share failed'); }
    } catch(e) { showToast('Share failed'); }
  }

  async function removeShare(email) {
    try {
      var res  = await fetch('/CVwebapp/api/contracts.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'unshare', contract_id: currentDraftId, shared_with_email: email})
      });
      var json = await res.json();
      if (json.ok) { loadShares(); showToast('Removed'); }
    } catch(e) {}
  }

  function escHTML(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
</script>
</body>
</html>
