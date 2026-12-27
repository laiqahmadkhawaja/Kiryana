/**
 * print-utils.js
 * Opens a clean print-only popup window containing just the report section.
 * No navbar, sidebar, or system chrome is printed.
 *
 * Usage: printSection('report-print-area', 'رپورٹ')
 *   containerId – id of the element wrapping the printable content
 *   title       – window title shown in the browser print dialog
 */
function printSection(containerId, title) {
    const el = document.getElementById(containerId);
    if (!el) { window.print(); return; }

    // Collect all <link rel="stylesheet"> hrefs from the host page
    const styleLinks = Array.from(document.querySelectorAll('link[rel="stylesheet"]'))
        .map(l => `<link rel="stylesheet" href="${l.href}">`)
        .join('\n');

    // Inline <style> blocks (Bootstrap overrides etc.)
    const styleBlocks = Array.from(document.querySelectorAll('style'))
        .map(s => `<style>${s.innerHTML}</style>`)
        .join('\n');

    // Current page language/direction so RTL Urdu still works
    const dir  = document.documentElement.getAttribute('dir')  || 'ltr';
    const lang = document.documentElement.getAttribute('lang') || 'en';
    const printedAt = new Date().toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true });

    // Build a minimal clean Excel-like concise print page
    const html = `<!DOCTYPE html>
<html lang="${lang}" dir="${dir}">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>${title || 'Print'}</title>
  ${styleLinks}
  ${styleBlocks}
  <style>
    /* Excel-like concise tabular print layout */
    * { box-shadow: none !important; }
    body, body[dir="rtl"] {
      background: #fff !important;
      color: #000 !important;
      padding: 0 !important;
      margin: 0 !important;
      font-size: 11px !important;
      line-height: 1.25 !important;
    }
    .no-print, .d-print-none, .top-navbar, .sidebar, .app-wrapper > .sidebar, .btn, button, .alert {
      display: none !important;
    }
    .print-meta-bar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      border-bottom: 2px solid #000;
      padding-bottom: 4px;
      margin-bottom: 8px;
      font-size: 10px;
      color: #333;
    }
    .card {
      border: 1px solid #999 !important;
      border-radius: 0 !important;
      margin-bottom: 8px !important;
      background: #fff !important;
    }
    .card-header, .card-body {
      padding: 5px 8px !important;
      background: #fff !important;
    }
    h1, h2, h3, h4, h5, h6 {
      margin: 0 0 2px 0 !important;
      line-height: 1.25 !important;
      color: #000 !important;
    }
    h2 { font-size: 14px !important; }
    h3, h4 { font-size: 13px !important; }
    h5, h6 { font-size: 11.5px !important; }
    .mb-3, .mb-4 { margin-bottom: 6px !important; }
    .p-3, .p-4 { padding: 6px 8px !important; }
    .table-responsive { overflow: visible !important; }
    .table, table {
      width: 100% !important;
      border-collapse: collapse !important;
      font-size: 10.5px !important;
      margin-bottom: 0 !important;
    }
    .table th, .table td, table th, table td,
    body[dir="rtl"] .table th, body[dir="rtl"] .table td {
      border: 1px solid #888 !important;
      padding: 3px 6px !important;
      line-height: 1.25 !important;
      vertical-align: middle !important;
      color: #000 !important;
      background: transparent !important;
      white-space: normal !important;
    }
    .table thead th, table thead th, body[dir="rtl"] .table thead th {
      background-color: #e9ecef !important;
      font-weight: 700 !important;
      font-size: 10.5px !important;
      border-bottom: 2px solid #333 !important;
      padding: 4px 6px !important;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    .table tbody tr:nth-child(even) td {
      background-color: #f8f9fa !important;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    .badge {
      border: 1px solid #777 !important;
      background: #f1f5f9 !important;
      color: #000 !important;
      padding: 1px 4px !important;
      font-size: 9px !important;
      font-weight: 600 !important;
      border-radius: 2px !important;
    }
    code { color: #000 !important; font-size: 10px !important; }
    @media print {
      body, body * { visibility: visible !important; }
      .no-print, .d-print-none, .btn, button { display: none !important; }
    }
    @page { margin: 8mm 10mm; }
  </style>
</head>
<body dir="${dir}">
  <div class="print-meta-bar">
    <strong>${title || 'Report'}</strong>
    <span>Printed: ${printedAt}</span>
  </div>
  ${el.outerHTML}
  <script>
    // Auto-print as soon as all stylesheets have loaded
    window.onload = function() {
      setTimeout(function() { window.print(); }, 400);
    };
  <\/script>
</body>
</html>`;

    const pw = window.open('', '_blank', 'width=900,height=700,scrollbars=yes');
    if (!pw) {
        // Popup blocked — fallback to legacy visibility trick
        alert('براہ کرم پاپ اپ کی اجازت دیں (Allow popups) تاکہ پرنٹ ہو سکے۔');
        return;
    }
    pw.document.open();
    pw.document.write(html);
    pw.document.close();
    pw.focus();
}
