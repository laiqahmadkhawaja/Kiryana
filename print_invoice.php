<?php
// print_invoice.php - Thermal Receipt & A4 Invoice Printing
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

header("Content-Type: text/html; charset=utf-8");

$sale_id = (int)($_GET['id'] ?? 0);
$auto_print = isset($_GET['auto_print']);
$format = $_GET['format'] ?? get_setting('receipt_printer_type', '80mm'); // 80mm, 58mm, a4, classic_ur
if (!in_array($format, ['80mm', '58mm', 'a4', 'classic_ur'])) {
    $format = '80mm';
}

$sale = db_fetch_one("SELECT s.*, u.full_name AS cashier_name, c.name AS cust_name, c.phone AS cust_phone, c.current_balance AS cust_current_balance 
    FROM sales s 
    LEFT JOIN users u ON s.created_by = u.id 
    LEFT JOIN customers c ON s.customer_id = c.id 
    WHERE s.id = $sale_id");

if (!$sale) {
    die("Invoice not found! بل نہیں ملا۔");
}

$items = db_fetch_all("SELECT si.*, p.name_ur AS prod_name_ur, p.name_en AS prod_name_en 
                       FROM sale_items si 
                       LEFT JOIN products p ON si.product_id = p.id 
                       WHERE si.sale_id = $sale_id");

$prev_balance = ($sale['customer_id'] > 0) ? ((float)$sale['cust_current_balance'] - (float)$sale['balance_amount']) : 0.00;
$net_bill_with_prev = (float)$sale['grand_total'] + $prev_balance;
$final_net_balance = ($sale['customer_id'] > 0) ? (float)$sale['cust_current_balance'] : (float)$sale['balance_amount'];

$store_name = get_setting('store_name_ur', 'المدینہ کریانہ اسٹور') . '<br><small>' . get_setting('store_name_en', 'Al-Madina Kiryana Store') . '</small>';
$store_phone = get_setting('phone', '0300-1234567');
$store_address = get_setting('address_ur', 'دکان نمبر 12، مین بازار، پاکستان');
$footer_note = get_setting('receipt_footer', 'تبدیلی یا واپسی 3 دن کے اندر بل کے ساتھ ممکن ہے۔ شکریہ!');
?>
<!DOCTYPE html>
<html lang="ur" dir="rtl" translate="no" class="notranslate">
<head>
    <meta charset="UTF-8">
    <meta name="google" content="notranslate">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>Invoice #<?php echo $sale['invoice_no']; ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Nastaliq+Urdu:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: Arial, "Helvetica Neue", Helvetica, "Segoe UI", Tahoma, sans-serif;
            font-weight: 700 !important;
            color: #000000 !important;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
            text-rendering: geometricPrecision;
            line-height: 1.35;
        }
        body {
            background-color: #f1f5f9;
            padding: 15px;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .no-print {
            margin-bottom: 15px;
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            justify-content: center;
        }
        .btn {
            background: #166534;
            color: #ffffff !important;
            border: none;
            padding: 7px 14px;
            border-radius: 5px;
            cursor: pointer;
            font-weight: 700 !important;
            text-decoration: none;
            font-size: 13px;
        }
        .btn-outline {
            background: #ffffff;
            color: #166534 !important;
            border: 1px solid #166534;
        }
        .receipt-container {
            background: #ffffff;
            padding: 8px 4px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
        }
        
        /* Thermal Width Standards */
        /* 58mm (2-inch roll) -> 46mm safe printable with right margin */
        .width-58mm {
            width: 46mm;
            max-width: 46mm;
            font-size: 11.5px;
        }
        /* 80mm (3-inch roll) -> 68mm safe printable with right margin */
        .width-80mm {
            width: 68mm;
            max-width: 68mm;
            font-size: 13.5px;
        }
        /* A4 standard invoice */
        .width-a4 {
            width: 210mm;
            min-height: 297mm;
            padding: 30px;
            font-size: 13px;
        }
        /* Classic Urdu Sale Invoice */
        .width-classic_ur {
            width: 148mm;
            max-width: 100%;
            padding: 18px 20px;
            font-size: 13px;
        }
        .classic-ur-font {
            font-family: 'Noto Nastaliq Urdu', Arial, sans-serif !important;
        }
        .classic-title-box {
            display: inline-block;
            padding: 2px 32px 6px;
            font-size: 20px;
            margin-bottom: 12px;
        }
        .classic-meta {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            font-size: 13px;
        }
        .classic-meta td {
            padding: 2px 4px;
        }
        .classic-table {
            width: 100%;
            border-collapse: collapse;
            border: 1.5px solid #000000;
        }
        .classic-table th, .classic-table td {
            border: 1px solid #000000;
            padding: 5px 8px;
        }
        .classic-table thead th {
            border-bottom: 1.5px solid #000000;
            text-align: center;
            font-size: 13.5px;
        }
        .classic-total-strip td {
            background-color: #d1d5db !important;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
            border-top: 1.5px solid #000000;
            border-bottom: 1.5px solid #000000;
            font-size: 14px;
        }
        .classic-summary-box {
            border: 1.5px solid #000000;
            border-top: none;
            padding: 6px 10px;
        }
        .classic-summary-table {
            width: 100%;
            border-collapse: collapse;
        }
        .classic-summary-table td {
            padding: 3px 4px;
        }
        .classic-red-label {
            color: #dc2626 !important;
            font-size: 14px;
        }
        .classic-dark-badge {
            display: inline-block;
            background-color: #1f2937 !important;
            color: #ffffff !important;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
            padding: 2px 14px;
            min-width: 105px;
            text-align: center;
            font-size: 13px;
        }
        .classic-bill-type {
            color: #9ca3af !important;
            font-size: 15px;
            letter-spacing: 0.5px;
        }
        .classic-urdu-notice {
            font-size: 12.5px;
            margin-top: 4px;
        }
        .classic-amount-underline {
            border-bottom: 1.5px solid #000000;
            display: inline-block;
            min-width: 85px;
            text-align: left;
            padding-bottom: 2px;
        }

        .text-center { text-align: center; }
        .text-start { text-align: right; }
        .text-end { text-align: left; }
        .fw-bold { font-weight: 700 !important; }
        
        .header {
            text-align: center;
            border-bottom: 2px dashed #000000;
            padding-bottom: 6px;
            margin-bottom: 6px;
        }
        .store-title {
            font-size: 1.35em;
            font-weight: 700 !important;
            line-height: 1.25;
            margin-bottom: 2px;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 5px;
            font-size: 0.8em;
            line-height: 1.25;
        }
        .meta-table td {
            padding: 1px 0;
            vertical-align: top;
        }
        .items-table, .total-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .items-table th {
            border-top: 2px dashed #000000;
            border-bottom: 2px dashed #000000;
            padding: 4px 1px;
            text-align: right;
            font-size: 1em;
        }
        .items-table td {
            padding: 3px 1px;
            vertical-align: top;
        }
        .total-table td {
            padding: 2px 0;
            vertical-align: middle;
        }
        .total-table td.total-label {
            font-size: 0.9em;
            padding-left: 4px;
        }
        .total-table td.total-val {
            white-space: nowrap;
            text-align: left;
            direction: ltr;
            unicode-bidi: isolate;
        }
        .grand-row {
            border-top: 2px dashed #000000;
            border-bottom: 2px dashed #000000;
            font-size: 1.12em;
        }
        .grand-row td {
            padding: 4px 0;
        }
        .footer {
            border-top: 2px dashed #000000;
            padding-top: 6px;
            margin-top: 4px;
            text-align: center;
            font-size: 0.9em;
        }

        @media print {
            html, body {
                background: #ffffff !important;
                background-color: #ffffff !important;
                color: #000000 !important;
                margin: 0 !important;
                padding: 0 !important;
                display: block !important;
                width: 100% !important;
                height: auto !important;
            }
            .no-print {
                display: none !important;
            }
            .receipt-container {
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 auto !important;
                display: block !important;
                visibility: visible !important;
                background: #ffffff !important;
            }
            .width-58mm {
                width: 46mm !important;
                max-width: 46mm !important;
                padding: 1mm 3mm 1mm 1mm !important;
                font-size: 11.5px !important;
            }
            .width-80mm {
                width: 68mm !important;
                max-width: 68mm !important;
                padding: 2mm 4mm 2mm 2mm !important;
                font-size: 13.5px !important;
            }
            .width-a4 {
                width: 100% !important;
                max-width: 210mm !important;
                padding: 10mm !important;
            }
            .width-classic_ur {
                width: 100% !important;
                max-width: 148mm !important;
                padding: 8mm !important;
            }
            @page {
                margin: 0;
                size: auto;
            }
        }
    </style>
</head>
<body>

<div class="no-print">
    <button onclick="window.print()" class="btn">🖨️ پرنٹ کریں (Print)</button>
    <a href="?id=<?php echo $sale_id; ?>&format=80mm" class="btn <?php echo $format == '80mm' ? '' : 'btn-outline'; ?>">80mm تھرمل</a>
    <a href="?id=<?php echo $sale_id; ?>&format=58mm" class="btn <?php echo $format == '58mm' ? '' : 'btn-outline'; ?>">58mm تھرمل</a>
    <a href="?id=<?php echo $sale_id; ?>&format=a4" class="btn <?php echo $format == 'a4' ? '' : 'btn-outline'; ?>">A4 انوائس</a>
    <a href="?id=<?php echo $sale_id; ?>&format=classic_ur" class="btn <?php echo $format == 'classic_ur' ? '' : 'btn-outline'; ?>">اردو کلاسک انوائس</a>
    <button onclick="window.close()" class="btn btn-outline">بند کریں (Close)</button>
</div>

<?php if ($format === 'classic_ur'): ?>
    <?php
        $total_qty = 0;
        foreach ($items as $it) {
            $total_qty += (float)$it['quantity'];
        }
        $bill_type_label = ($sale['sale_type'] === 'cash' && (float)$sale['balance_amount'] <= 0) ? 'CASH Bill' : 'CREDIT Bill';
    ?>
    <div class="receipt-container width-classic_ur" id="receiptArea">
        <div class="text-center">
            <div class="classic-title-box classic-ur-font">سیل انوائس</div>
            <div style="font-size: 12px; margin-bottom: 6px;">
                <?php echo htmlspecialchars(get_setting('store_name_ur', 'المدینہ کریانہ اسٹور')); ?> | فون: <?php echo htmlspecialchars($store_phone); ?>
            </div>
        </div>

        <table class="classic-meta">
            <tr>
                <td class="text-start" style="width: 65%;">
                    <span class="classic-ur-font">انوائس نمبر:</span>
                    &nbsp; <?php echo htmlspecialchars($sale['invoice_no']); ?>
                </td>
                <td class="text-end" style="width: 35%;">
                    <span class="classic-ur-font">تاریخ:</span>
                    &nbsp; <?php echo date('d-m-Y', strtotime($sale['created_at'])); ?>
                </td>
            </tr>
            <tr>
                <td colspan="2" class="text-start">
                    <span class="classic-ur-font">نام :</span>
                    &nbsp; <?php echo htmlspecialchars($sale['cust_name'] ?: ($sale['customer_name'] ?? 'واک ان کسٹمر')); ?>
                </td>
            </tr>
        </table>

        <table class="classic-table">
            <thead>
                <tr>
                    <th style="width: 52%;" class="classic-ur-font">آئٹم نام</th>
                    <th style="width: 14%;" class="classic-ur-font">یونٹ</th>
                    <th style="width: 14%;" class="classic-ur-font">تعداد</th>
                    <th style="width: 20%;" class="classic-ur-font">رقم</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $it):
                    $urdu_name = !empty($it['prod_name_ur']) ? $it['prod_name_ur'] : $it['product_name'];
                    $qty_val = (float)$it['quantity'];
                    $qty_fmt = (floor($qty_val) == $qty_val) ? number_format($qty_val, 0) : rtrim(rtrim(number_format($qty_val, 3), '0'), '.');
                ?>
                <tr>
                    <td class="text-start classic-ur-font"><?php echo htmlspecialchars($urdu_name); ?></td>
                    <td class="text-center"><?php echo htmlspecialchars($it['unit_name'] ?: 'PCS'); ?></td>
                    <td class="text-center"><?php echo $qty_fmt; ?></td>
                    <td class="text-end"><?php echo number_format($it['subtotal'], 0); ?></td>
                </tr>
                <?php endforeach; ?>
                <tr class="classic-total-strip">
                    <td colspan="2" class="text-start classic-ur-font">کل میزان</td>
                    <td class="text-center"><?php echo (floor($total_qty) == $total_qty) ? number_format($total_qty, 0) : rtrim(rtrim(number_format($total_qty, 3), '0'), '.'); ?></td>
                    <td class="text-end"><?php echo number_format($sale['grand_total'], 0); ?></td>
                </tr>
            </tbody>
        </table>

        <div class="classic-summary-box">
            <table class="classic-summary-table">
                <?php if ($sale['discount_amount'] > 0): ?>
                <tr>
                    <td style="width: 55%;"></td>
                    <td class="text-center" style="width: 25%;">رعایت:</td>
                    <td class="text-end" style="width: 20%;">- <?php echo number_format($sale['discount_amount'], 0); ?></td>
                </tr>
                <?php endif; ?>
                <tr>
                    <td style="width: 55%;"></td>
                    <td class="text-center" style="width: 25%;"><span class="classic-red-label classic-ur-font">نیٹ بل:</span></td>
                    <td class="text-end" style="width: 20%;"><?php echo number_format($sale['grand_total'], 0); ?></td>
                </tr>
                <tr>
                    <td></td>
                    <td class="text-center"><span class="classic-dark-badge classic-ur-font">سابقہ بیلنس:</span></td>
                    <td class="text-end"><?php echo number_format($prev_balance, 0); ?></td>
                </tr>
            </table>
        </div>

        <table class="classic-summary-table" style="margin-top: 6px;">
            <tr>
                <td class="text-start" style="width: 55%; vertical-align: top;">
                    <div class="classic-bill-type"><?php echo $bill_type_label; ?></div>
                    <div class="classic-urdu-notice classic-ur-font">اپنا مال موقع پر چیک کر لیں، بعد میں ہم ذمہ دار نہ ہوں گے</div>
                </td>
                <td class="text-center" style="width: 25%; vertical-align: top;"></td>
                <td class="text-end" style="width: 20%; vertical-align: top; font-size: 14px;">
                    <?php echo number_format($net_bill_with_prev, 0); ?>
                </td>
            </tr>
            <tr>
                <td></td>
                <td class="text-center"><span class="classic-ur-font">کیش موصول:</span></td>
                <td class="text-end"><span class="classic-amount-underline"><?php echo number_format($sale['paid_amount'], 0); ?></span></td>
            </tr>
            <tr>
                <td></td>
                <td class="text-center"><span class="classic-dark-badge classic-ur-font">نیٹ بیلنس:</span></td>
                <td class="text-end"><?php echo number_format($final_net_balance, 0); ?></td>
            </tr>
        </table>
    </div>
<?php else: ?>
<div class="receipt-container width-<?php echo $format; ?>" id="receiptArea">
    <?php $cust_disp = trim($sale['cust_name'] ?: ($sale['customer_name'] ?? '')); ?>
    <?php if ($sale['customer_id'] > 0 && $cust_disp !== ''): ?>
    <div style="text-align: center; border-bottom: 2px solid #000000; padding: 2px 2px 6px; margin-bottom: 6px; font-size: 1.45em; font-weight: 800 !important; line-height: 1.3;">
        <?php echo htmlspecialchars($cust_disp); ?>
    </div>
    <?php endif; ?>
    <!-- Header -->
    <div class="header">
        <div class="store-title"><?php echo $store_name; ?></div>
        <div><?php echo htmlspecialchars($store_address); ?></div>
        <div>فون: <span dir="ltr" style="unicode-bidi: isolate; display: inline-block;"><?php echo htmlspecialchars($store_phone); ?></span></div>
    </div>

    <!-- Invoice Meta (Compact) -->
    <table class="meta-table">
        <tr>
            <td class="text-start">بل: <strong dir="ltr" style="unicode-bidi: isolate; display: inline-block;"><?php echo $sale['invoice_no']; ?></strong></td>
            <td class="text-end" style="white-space: nowrap;"><span dir="ltr" style="unicode-bidi: isolate; display: inline-block;"><?php echo date('d-m-y h:i A', strtotime($sale['created_at'])); ?></span></td>
        </tr>
        <tr>
            <td class="text-start">گاہک: <strong><?php echo htmlspecialchars($sale['cust_name'] ?: ($sale['customer_name'] ?? 'عام خریدار')); ?></strong></td>
            <td class="text-end">کیشیئر: <?php echo htmlspecialchars($sale['cashier_name'] ?? 'Admin'); ?></td>
        </tr>
        <?php if (!empty($sale['cust_phone'])): ?>
        <tr>
            <td colspan="2" class="text-start">فون: <span dir="ltr" style="unicode-bidi: isolate; display: inline-block;"><?php echo htmlspecialchars($sale['cust_phone']); ?></span></td>
        </tr>
        <?php endif; ?>
    </table>

    <!-- Items Table (Row 1: Qty + Unit + Item Name from Right | Row 2: Rate + Total) -->
    <table class="items-table">
        <thead>
            <tr>
                <th class="text-start" style="width: 68%;">تعداد / آئٹم</th>
                <th class="text-end" style="width: 32%;">ریٹ / رقم</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $it):
                $q_val = (float)$it['quantity'];
                $q_fmt = (floor($q_val) == $q_val) ? number_format($q_val, 0) : rtrim(rtrim(number_format($q_val, 3), '0'), '.');
            ?>
                <tr>
                    <td colspan="2" class="text-start fw-bold" style="padding: 4px 1px 1px; font-size: 1.04em;">
                        <span dir="ltr" style="unicode-bidi: isolate; display: inline-block; margin-left: 6px;"><?php echo $q_fmt . ' ' . htmlspecialchars($it['unit_name']); ?></span>
                        <?php echo htmlspecialchars($it['product_name']); ?>
                    </td>
                </tr>
                <tr style="border-bottom: 1px dashed #000000;">
                    <td class="text-start" style="padding: 1px 1px 4px; font-size: 0.9em;">
                        ریٹ: <span dir="ltr" style="unicode-bidi: isolate; display: inline-block;"><?php echo number_format($it['unit_price'], 2); ?></span>
                    </td>
                    <td class="text-end fw-bold" style="padding: 1px 1px 4px; white-space: nowrap;">
                        <span dir="ltr" style="unicode-bidi: isolate; display: inline-block;">Rs. <?php echo number_format($it['subtotal'], 2); ?></span>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- Totals Table -->
    <table class="total-table">
        <tr>
            <td class="total-label">میزان (Subtotal):</td>
            <td class="total-val">Rs. <?php echo number_format($sale['subtotal'], 2); ?></td>
        </tr>
        <?php if ($sale['discount_amount'] > 0): ?>
        <tr>
            <td class="total-label">رعایت (Discount):</td>
            <td class="total-val">- Rs. <?php echo number_format($sale['discount_amount'], 2); ?></td>
        </tr>
        <?php endif; ?>
        <tr class="grand-row">
            <td class="total-label"><strong>کل رقم (Total):</strong></td>
            <td class="total-val"><strong>Rs. <?php echo number_format($sale['grand_total'], 2); ?></strong></td>
        </tr>
        <?php if ($sale['change_amount'] > 0): ?>
        <tr>
            <td class="total-label">واپسی (Change):</td>
            <td class="total-val fw-bold">Rs. <?php echo number_format($sale['change_amount'], 2); ?></td>
        </tr>
        <?php endif; ?>
        <?php if ($sale['balance_amount'] > 0): ?>
        <tr>
            <td class="total-label" style="color: #000000 !important;">ادھار (Balance Due):</td>
            <td class="total-val fw-bold" style="color: #000000 !important;">Rs. <?php echo number_format($sale['balance_amount'], 2); ?></td>
        </tr>
        <?php if ($sale['customer_id'] > 0): ?>
        <tr>
            <td class="total-label">موجودہ کھاتہ بقایا:</td>
            <td class="total-val fw-bold">Rs. <?php echo number_format($sale['cust_current_balance'], 2); ?></td>
        </tr>
        <?php endif; ?>
        <?php endif; ?>
    </table>

    <!-- Footer -->
    <div class="footer">
        <p><?php echo htmlspecialchars($footer_note); ?></p>
        <p style="font-size: 0.82em; margin-top: 4px; direction: ltr;">Software by: KH Soft<br>03150709606 (Whatsapp)</p>
    </div>
</div>
<?php endif; ?>

<?php if ($auto_print): ?>
<script>
window.onload = function() {
    window.print();
};
</script>
<?php endif; ?>

</body>
</html>

