<?php
/**
 * Local WhatsApp (Baileys) Control & Status Proxy API
 */
header('Content-Type: application/json');
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/whatsapp.php';

if (!isAdminLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$action = $_REQUEST['action'] ?? 'status';
$baseUrl = getLocalWaServiceUrl();

function callLocalWaService($method, $endpoint, $payload = null, $timeout = 15) {
    global $baseUrl;
    $url = $baseUrl . $endpoint;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);

    $headers = ['Accept: application/json'];
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            $headers[] = 'Content-Type: application/json';
        }
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $response = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || !empty($curlErr)) {
        return [
            'ok' => false,
            'service_running' => false,
            'http_code' => 0,
            'data' => [
                'success' => false,
                'connected' => false,
                'status' => 'service_offline',
                'service_running' => false,
                'message' => 'Service WhatsApp Lokal belum berjalan (' . $curlErr . ')'
            ]
        ];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        $decoded = ['success' => false, 'message' => 'Respon tidak valid dari service WhatsApp lokal'];
    }
    $decoded['service_running'] = true;

    return [
        'ok' => ($httpCode >= 200 && $httpCode < 300),
        'service_running' => true,
        'http_code' => $httpCode,
        'data' => $decoded
    ];
}

switch ($action) {
    case 'status':
        $autostart = ($_GET['autostart'] ?? '1') === '1' ? '?autostart=1' : '';
        $res = callLocalWaService('GET', '/status' . $autostart, null, 10);
        echo json_encode($res['data']);
        break;

    case 'start':
        $res = callLocalWaService('POST', '/start', [], 10);
        echo json_encode($res['data']);
        break;

    case 'refresh_qr':
        $res = callLocalWaService('POST', '/refresh-qr', [], 15);
        echo json_encode($res['data']);
        break;

    case 'logout':
        $res = callLocalWaService('POST', '/logout', [], 15);
        echo json_encode($res['data']);
        break;

    case 'groups':
        $res = callLocalWaService('GET', '/groups', null, 15);
        echo json_encode($res['data']);
        break;

    case 'test_send':
        $phone = trim($_POST['phone'] ?? '');
        $message = trim($_POST['message'] ?? '');
        if ($message === '') {
            $message = "✅ Test pesan dari WhatsApp Lokal GEMBOK berhasil terkirim pada " . date('d-m-Y H:i:s');
        }
        if ($phone === '') {
            echo json_encode(['success' => false, 'message' => 'Nomor tujuan wajib diisi.']);
            break;
        }
        $cleanPhone = preg_match('/@(g\.us|s\.whatsapp\.net|lid)$/i', $phone)
            ? $phone
            : preg_replace('/[^0-9]/', '', $phone);
        if (!preg_match('/@(g\.us|s\.whatsapp\.net|lid)$/i', $cleanPhone) && substr($cleanPhone, 0, 1) === '0') {
            $cleanPhone = '62' . substr($cleanPhone, 1);
        }
        $res = sendLocalBaileysWhatsApp($cleanPhone, $message);
        echo json_encode($res);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenal']);
        break;
}
