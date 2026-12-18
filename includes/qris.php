<?php
/**
 * QRIS Helper (Static Image & Dynamic EMVCo Payload Generator)
 */

function getQrisConfig() {
    $merchantName = getSetting('QRIS_MERCHANT_NAME', '');
    if ($merchantName === '') {
        $merchantName = getSetting('app_name', 'GEMBOK');
    }

    $instructions = getSetting('QRIS_INSTRUCTIONS', '');
    if ($instructions === '') {
        $instructions = 'Scan QRIS di atas menggunakan GoPay, DANA, OVO, ShopeePay, LinkAja, atau Mobile Banking, lalu upload bukti pembayaran.';
    }

    return [
        'merchant_name' => $merchantName,
        'payload' => trim((string)getSetting('QRIS_PAYLOAD', '')),
        'image' => trim((string)getSetting('QRIS_IMAGE', '')),
        'fee' => max(0, (int)getSetting('QRIS_FEE', '0')),
        'instructions' => $instructions,
        'enable_customer' => getSetting('ENABLE_QRIS_CUSTOMER', '0') === '1',
        'enable_sales' => getSetting('ENABLE_QRIS_SALES', '0') === '1'
    ];
}

function isQrisConfigured() {
    $cfg = getQrisConfig();
    if ($cfg['payload'] !== '') {
        return true;
    }
    if ($cfg['image'] !== '') {
        $fullPath = dirname(__DIR__) . '/' . ltrim($cfg['image'], '/');
        return file_exists($fullPath);
    }
    return false;
}

/**
 * Standard EMVCo CRC-16/CCITT-FALSE (Poly: 0x1021, Init: 0xFFFF)
 */
function calculateQrisCrc16($str) {
    $crc = 0xFFFF;
    $len = strlen($str);
    for ($c = 0; $c < $len; $c++) {
        $crc ^= (ord($str[$c]) << 8);
        for ($i = 0; $i < 8; $i++) {
            if ($crc & 0x8000) {
                $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
            } else {
                $crc = ($crc << 1) & 0xFFFF;
            }
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

/**
 * Parse top-level EMVCo TLV tags from a QRIS payload string
 */
function parseEmvQrisTlv($payload) {
    $payload = preg_replace('/[\r\n]+/', '', trim((string)$payload));
    $tags = [];
    $pos = 0;
    $len = strlen($payload);

    while ($pos + 4 <= $len) {
        $tag = substr($payload, $pos, 2);
        $lenStr = substr($payload, $pos + 2, 2);
        if (!ctype_digit($lenStr)) {
            return null;
        }
        $valLen = (int)$lenStr;
        $pos += 4;
        if ($pos + $valLen > $len) {
            return null;
        }
        $value = substr($payload, $pos, $valLen);
        $pos += $valLen;
        $tags[$tag] = $value;
    }

    return ($pos === $len && isset($tags['00'])) ? $tags : null;
}

/**
 * Convert a Static QRIS string into Dynamic QRIS with exact payment amount
 */
function generateDynamicQris($staticQris, $amount) {
    $staticQris = preg_replace('/[\r\n]+/', '', trim((string)$staticQris));
    if ($staticQris === '') {
        return '';
    }

    $amountInt = (int)round((float)$amount);
    if ($amountInt <= 0) {
        return $staticQris;
    }

    $tags = parseEmvQrisTlv($staticQris);
    if ($tags === null) {
        return $staticQris;
    }

    // Set Point of Initiation Method: 12 = Dynamic QR
    $tags['01'] = '12';
    // Set Transaction Amount (Tag 54)
    $tags['54'] = (string)$amountInt;
    // Remove old CRC (Tag 63) before recomputing
    unset($tags['63']);

    // Rebuild payload keeping standard EMVCo tag order (54 placed right before 58 if missing)
    $ordered = [];
    $inserted54 = false;
    foreach ($tags as $tag => $value) {
        if ($tag === '54') {
            continue;
        }
        if ((int)$tag > 54 && !$inserted54) {
            $ordered['54'] = (string)$amountInt;
            $inserted54 = true;
        }
        $ordered[$tag] = $value;
    }
    if (!$inserted54) {
        $ordered['54'] = (string)$amountInt;
    }

    $body = '';
    foreach ($ordered as $tag => $value) {
        $valLen = str_pad((string)strlen($value), 2, '0', STR_PAD_LEFT);
        $body .= $tag . $valLen . $value;
    }

    $bodyWithCrcPrefix = $body . '6304';
    return $bodyWithCrcPrefix . calculateQrisCrc16($bodyWithCrcPrefix);
}
