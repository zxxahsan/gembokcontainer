<?php
/**
 * Render Dynamic QRIS PNG via local Node QR service
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/qris.php';
require_once dirname(__DIR__) . '/includes/whatsapp.php';

if (!isAdminLoggedIn() && !isCustomerLoggedIn() && !isSalesLoggedIn()) {
    http_response_code(401);
    exit('Unauthorized');
}

$cfg = getQrisConfig();
if ($cfg['payload'] === '') {
    http_response_code(404);
    exit('QRIS payload not configured');
}

$amount = 0;
$invoiceId = isset($_GET['invoice_id']) ? (int)$_GET['invoice_id'] : 0;

if ($invoiceId > 0) {
    if (isCustomerLoggedIn() && !isAdminLoggedIn()) {
        $cust = getCurrentCustomer();
        $inv = fetchOne("SELECT amount, customer_id FROM invoices WHERE id = ? AND customer_id = ?", [$invoiceId, $cust['id']]);
    } else {
        $inv = fetchOne("SELECT amount, customer_id FROM invoices WHERE id = ?", [$invoiceId]);
    }
    if (!$inv) {
        http_response_code(404);
        exit('Invoice not found');
    }
    $qrisCalc = calculateCustomerQrisTotal($inv['amount'], (int)$inv['customer_id']);
    $amount = $qrisCalc['total_amount'];
} elseif (isset($_GET['amount'])) {
    $rawAmount = (float)$_GET['amount'];
    if ($rawAmount > 0) {
        $amount = $rawAmount + $cfg['fee'];
    }
}

$dynamicPayload = generateDynamicQris($cfg['payload'], $amount);
if ($dynamicPayload === '') {
    http_response_code(400);
    exit('Invalid QRIS payload');
}

$url = getLocalWaServiceUrl() . '/qr-png?text=' . urlencode($dynamicPayload);
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
curl_setopt($ch, CURLOPT_TIMEOUT, 8);
$png = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($png === false || $httpCode !== 200) {
    http_response_code(503);
    exit('QR renderer offline');
}

header('Content-Type: image/png');
header('Cache-Control: no-store');
echo $png;
