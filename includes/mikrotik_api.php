<?php

// Ensure config is loaded
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

function getMikrotikSettings($routerId = null)
{
    // If routerId is provided, always fetch that specific router
    if ($routerId !== null && (int)$routerId > 0) {
        $router = fetchOne("SELECT * FROM routers WHERE id = ?", [$routerId]);
        if ($router) {
            return [
                'id' => $router['id'],
                'host' => $router['host'],
                'user' => $router['username'],
                'pass' => $router['password'],
                'port' => (int) $router['port'],
                'name' => $router['name']
            ];
        }
    }

    static $settings = null;
    if ($settings === null) {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $activeRouterId = $_SESSION['active_router_id'] ?? null;

        $router = null;
        if ($activeRouterId) {
            $router = fetchOne("SELECT * FROM routers WHERE id = ?", [$activeRouterId]);
        }

        if (!$router) {
            // Try to get active router or first router
            $router = fetchOne("SELECT * FROM routers WHERE is_active = 1 LIMIT 1");
            if (!$router) {
                $router = fetchOne("SELECT * FROM routers LIMIT 1");
            }
        }

        if ($router) {
            $_SESSION['active_router_id'] = $router['id'];
            $settings = [
                'id' => $router['id'],
                'host' => $router['host'],
                'user' => $router['username'],
                'pass' => $router['password'],
                'port' => (int) $router['port'],
                'name' => $router['name']
            ];
            return $settings;
        }

        // Bridge migration/Fallback: Get from legacy settings table
        $settings = [
            'id' => 0,
            'host' => defined('MIKROTIK_HOST') ? MIKROTIK_HOST : '',
            'user' => defined('MIKROTIK_USER') ? MIKROTIK_USER : '',
            'pass' => defined('MIKROTIK_PASS') ? MIKROTIK_PASS : '',
            'port' => defined('MIKROTIK_PORT') ? MIKROTIK_PORT : 8728,
            'name' => 'Default Router'
        ];

        $dbSettings = fetchAll("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('MIKROTIK_HOST', 'MIKROTIK_USER', 'MIKROTIK_PASS', 'MIKROTIK_PORT')");
        foreach ($dbSettings as $s) {
            switch ($s['setting_key']) {
                case 'MIKROTIK_HOST':
                    $settings['host'] = $s['setting_value'];
                    break;
                case 'MIKROTIK_USER':
                    $settings['user'] = $s['setting_value'];
                    break;
                case 'MIKROTIK_PASS':
                    $settings['pass'] = $s['setting_value'];
                    break;
                case 'MIKROTIK_PORT':
                    $settings['port'] = (int) $s['setting_value'];
                    break;
            }
        }
    }
    return $settings;
}

// Get all routers from database
function getAllRouters()
{
    return fetchAll("SELECT * FROM routers ORDER BY name ASC");
}

/**
 * Log MikroTik action to database
 */
function mikrotikLog($routerId, $action, $target, $status, $message) {
    global $pdo; // Use global pdo from db.php
    if (!isset($pdo)) {
        require_once __DIR__ . '/db.php';
        $pdo = getDB();
    }
    
    try {
        insert('mikrotik_logs', [
            'router_id' => (int)$routerId,
            'action' => $action,
            'target_user' => $target,
            'status' => $status,
            'message' => $message
        ]);
    } catch (Throwable $e) {
        // Fallback to error log if DB fails
        logError("Failed to log MikroTik action: " . $e->getMessage());
    }
}
/**
 * Get a persistent MikroTik connection for the remainder of the request
 * @param int|null $routerId Specific router to connect to
 */
function getMikrotikConnection($routerId = null)
{
    static $sockets = [];
    static $lastHosts = [];

    // Resolve actual routerId
    $mikrotik = getMikrotikSettings($routerId);
    $rId = (int)($mikrotik['id'] ?? 0);
    $currentHost = $mikrotik['host'] . ':' . $mikrotik['port'];

    // If socket is dead or doesn't exist for this router, reconnect
    if (!isset($sockets[$rId]) || !is_resource($sockets[$rId]) || feof($sockets[$rId]) || ($lastHosts[$rId] ?? '') !== $currentHost) {
        if (isset($sockets[$rId]) && is_resource($sockets[$rId])) {
            @fclose($sockets[$rId]);
        }

        $sockets[$rId] = mikrotikConnect($rId);
        if ($sockets[$rId]) {
            if (!mikrotikLogin($sockets[$rId], $rId)) {
                @fclose($sockets[$rId]);
                $sockets[$rId] = null;
            } else {
                $lastHosts[$rId] = $currentHost;
            }
        }
    }

    return $sockets[$rId];
}

function mikrotikConnect($routerId = null)
{
    $mikrotik = getMikrotikSettings($routerId);

    if (empty($mikrotik['host']) || empty($mikrotik['user'])) {
        logError("MikroTik config incomplete: host or user is empty");
        return false;
    }

    $socket = @fsockopen($mikrotik['host'], $mikrotik['port'], $errno, $errstr, 5);

    if (!$socket) {
        logError("MikroTik connection failed: $errstr ($errno)");
        return false;
    }

    stream_set_timeout($socket, 5);
    stream_set_blocking($socket, true);

    return $socket;
}

function mikrotikLogin($socket, $routerId = null)
{
    $mikrotik = getMikrotikSettings($routerId);
    $username = $mikrotik['user'];
    $password = $mikrotik['pass'];

    // Method 1: Plain text password (RouterOS 6.43+)
    // This is the preferred method for modern RouterOS
    mikrotikWrite($socket, '/login');
    mikrotikWrite($socket, '=name=' . $username);
    mikrotikWrite($socket, '=password=' . $password);
    mikrotikWrite($socket, ''); // End sentence

    $response = mikrotikReadSentence($socket);

    // Check if login succeeded
    foreach ($response as $word) {
        if ($word === '!done') {
            return true;
        }
    }

    // If plain text method failed, try MD5 challenge-response (older RouterOS)
    // Reconnect is needed, but we'll try a different approach

    // Method 2: MD5 Challenge-Response (RouterOS pre-6.43)
    mikrotikWrite($socket, '/login');
    mikrotikWrite($socket, ''); // End sentence

    $response = mikrotikReadSentence($socket);

    if (empty($response)) {
        return false;
    }

    // Extract challenge from response
    $challenge = null;
    foreach ($response as $word) {
        if (strpos($word, '=ret=') === 0) {
            $challenge = substr($word, 5);
            break;
        }
    }

    if (!$challenge) {
        return false;
    }

    // Calculate MD5 hash
    $hash = md5(chr(0) . $password . pack('H*', $challenge), true);

    // Send login with hash
    mikrotikWrite($socket, '/login');
    mikrotikWrite($socket, '=name=' . $username);
    mikrotikWrite($socket, '=response=' . bin2hex($hash));
    mikrotikWrite($socket, ''); // End sentence

    // Read response
    $response = mikrotikReadSentence($socket);

    // Check if login succeeded
    foreach ($response as $word) {
        if ($word === '!done') {
            return true;
        }
    }

    return false;
}

function mikrotikWrite($socket, $word)
{
    if ($word === '') {
        fwrite($socket, chr(0));
        return;
    }

    $len = strlen($word);
    $encodedLen = '';

    if ($len < 0x80) {
        $encodedLen = chr($len);
    } elseif ($len < 0x4000) {
        $encodedLen = chr(($len >> 8) | 0x80) . chr($len & 0xFF);
    } elseif ($len < 0x200000) {
        $encodedLen = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    } elseif ($len < 0x10000000) {
        $encodedLen = chr(($len >> 24) | 0xE0) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    } else {
        $encodedLen = chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    }

    fwrite($socket, $encodedLen . $word);
}

function mikrotikWriteCommand($socket, $command)
{
    mikrotikWrite($socket, $command);
}

function mikrotikWriteWord($socket, $word)
{
    mikrotikWrite($socket, $word);
}

function mikrotikReadSentence($socket)
{
    $words = [];
    while (true) {
        $byte = fread($socket, 1);
        if ($byte === false || $byte === '')
            break;

        $byte = ord($byte);
        $len = 0;

        if (($byte & 0x80) == 0x00) {
            $len = $byte;
        } elseif (($byte & 0xC0) == 0x80) {
            $len = (($byte & 0x3F) << 8) + ord(fread($socket, 1));
        } elseif (($byte & 0xE0) == 0xC0) {
            $len = (($byte & 0x1F) << 16) + (ord(fread($socket, 1)) << 8) + ord(fread($socket, 1));
        } elseif (($byte & 0xF0) == 0xE0) {
            $len = (($byte & 0x0F) << 24) + (ord(fread($socket, 1)) << 16) + (ord(fread($socket, 1)) << 8) + ord(fread($socket, 1));
        } elseif (($byte & 0xF8) == 0xF0) {
            $len = (ord(fread($socket, 1)) << 24) + (ord(fread($socket, 1)) << 16) + (ord(fread($socket, 1)) << 8) + ord(fread($socket, 1));
        }

        if ($len == 0) {
            break;
        }

        $word = '';
        $remaining = $len;
        while ($remaining > 0) {
            $chunk = fread($socket, $remaining);
            if ($chunk === false || $chunk === '')
                break;
            $word .= $chunk;
            $remaining -= strlen($chunk);
        }

        $words[] = $word;
    }

    return $words;
}

function mikrotikRead($socket)
{
    return mikrotikReadSentence($socket);
}

/**
 * Run a raw API command on Mikrotik (v2.3)
 * Use for /system/scheduler/add, /ip/address/add, etc.
 */
function mikrotikRunRaw($routerId, $menu, $params = []) {
    $socket = getMikrotikConnection($routerId);
    if (!$socket) return false;

    mikrotikWrite($socket, $menu);
    foreach ($params as $k => $v) {
        mikrotikWrite($socket, "={$k}={$v}");
    }
    mikrotikWrite($socket, "");

    $done = false;
    $timeout = time() + 5;
    $success = false;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            if ($word === '!done') { $done = true; $success = true; break; }
            if (strpos($word, '!trap') === 0) { $done = true; $success = false; break; }
        }
    }
    return $success;
}

function mikrotikQuery($command, $params = [])
{
    $socket = getMikrotikConnection();
    if (!$socket) {
        return [];
    }

    // Send command
    mikrotikWrite($socket, $command);
    foreach ($params as $key => $value) {
        mikrotikWrite($socket, "={$key}={$value}");
    }
    mikrotikWrite($socket, ''); // End sentence

    // Read response — mikrotikRead() returns an array of words
    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    return mikrotikParseResponse($allWords);
}

function mikrotikParseResponse($response)
{
    $results = [];
    $current = [];

    foreach ($response as $word) {
        if ($word === '!re') {
            if (!empty($current)) {
                $results[] = $current;
                $current = [];
            }
        } elseif ($word === '!done' || strpos($word, '!trap') === 0) {
            if (!empty($current)) {
                $results[] = $current;
            }
            break;
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1); // Remove leading '='
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $current[$parts[0]] = $parts[1];
            }
        }
    }

    return $results;
}

function mikrotikSetProfile($username, $profile, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return false;
    }

    // Find user and get their secret ID
    mikrotikWrite($socket, '/ppp/secret/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, ''); // End sentence

    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $parsed = mikrotikParseUsers($allWords);

    if (empty($parsed)) {
        return false;
    }

    // Get the secret ID from first user
    $secretId = $parsed[0]['.id'] ?? null;
    if (!$secretId) {
        return false;
    }

    // Update profile using secret ID
    mikrotikWrite($socket, '/ppp/secret/set');
    mikrotikWrite($socket, '=.id=' . $secretId);
    mikrotikWrite($socket, '=profile=' . $profile);
    mikrotikWrite($socket, ''); // End sentence

    // Read response to confirm
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    return true;
}

function mikrotikGetPppoeUsers($routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return [];
    }

    mikrotikWrite($socket, '/ppp/secret/print');
    mikrotikWrite($socket, ''); // End sentence

    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 30; // 30 second timeout for large user lists

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) {
            break;
        }

        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    return mikrotikParseUsers($allWords);
}

/**
 * Fetch PPPoE secrets from all configured MikroTik routers keyed by [routerId][username] and ['__any'][username].
 */
function mikrotikGetPppoeSecretsMap()
{
    $map = ['__any' => []];
    $routerIds = [0];

    try {
        $routers = getAllRouters();
        if (is_array($routers)) {
            foreach ($routers as $r) {
                $rid = (int)($r['id'] ?? 0);
                if ($rid > 0 && !in_array($rid, $routerIds, true)) {
                    $routerIds[] = $rid;
                }
            }
        }
    } catch (Throwable $e) {}

    foreach ($routerIds as $rid) {
        $ridArg = $rid > 0 ? $rid : null;
        $users = mikrotikGetPppoeUsers($ridArg);
        if (!isset($map[$rid])) {
            $map[$rid] = [];
        }
        foreach ($users as $u) {
            $uname = trim((string)($u['name'] ?? ''));
            if ($uname === '') {
                continue;
            }
            $pass = (string)($u['password'] ?? '');
            $map[$rid][$uname] = $pass;
            if (!isset($map['__any'][$uname]) || $map['__any'][$uname] === '') {
                $map['__any'][$uname] = $pass;
            }
        }
    }

    return $map;
}

function mikrotikParseUsers($response)
{
    // $response is now an array of words from binary protocol
    // Format: =key=value (e.g., =name=user1)
    $users = [];
    $currentUser = [];

    foreach ($response as $word) {
        if ($word === '!done') {
            if (!empty($currentUser)) {
                $users[] = $currentUser;
                $currentUser = [];
            }
            break;
        }

        if ($word === '!re') {
            if (!empty($currentUser)) {
                $users[] = $currentUser;
                $currentUser = [];
            }
        } elseif (strpos($word, '=') === 0) {
            // Format: =key=value, so remove first '=' then split
            $word = substr($word, 1); // Remove leading '='
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentUser[$parts[0]] = $parts[1];
            }
        }
    }

    return $users;
}

// Add PPPoE Secret
function mikrotikAddSecret($name, $password, $profile = 'default', $routerId = null, $service = 'pppoe')
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        $msg = 'Cannot connect to MikroTik router #' . ($routerId ?: 'Default');
        mikrotikLog($routerId, 'ADD_SECRET', $name, 'failed', $msg);
        return ['success' => false, 'message' => $msg];
    }

    mikrotikWrite($socket, '/ppp/secret/add');
    mikrotikWrite($socket, '=name=' . $name);
    mikrotikWrite($socket, '=password=' . $password);
    mikrotikWrite($socket, '=profile=' . $profile);
    mikrotikWrite($socket, '=service=' . $service);
    mikrotikWrite($socket, ''); // End sentence

    $response = mikrotikReadSentence($socket);

    foreach ($response as $word) {
        if ($word === '!done') {
            mikrotikLog($routerId, 'ADD_SECRET', $name, 'success', "Successfully added secret with profile $profile");
            return ['success' => true, 'message' => 'User added successfully'];
        }
        if (strpos($word, '!trap') === 0) {
            $message = 'Unknown error';
            foreach ($response as $w) {
                if (strpos($w, '=message=') === 0) {
                    $message = substr($w, 9);
                    break;
                }
            }
            mikrotikLog($routerId, 'ADD_SECRET', $name, 'failed', $message);
            return ['success' => false, 'message' => $message];
        }
    }

    mikrotikLog($routerId, 'ADD_SECRET', $name, 'failed', 'Unknown response from router');
    return ['success' => false, 'message' => 'Unknown response'];
}

// Update PPPoE Secret
function mikrotikUpdateSecret($username, $data, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        $msg = 'Cannot connect to MikroTik router #' . ($routerId ?: 'Default');
        mikrotikLog($routerId, 'UPDATE_SECRET', $username, 'failed', $msg);
        return ['success' => false, 'message' => $msg];
    }

    // First find the .id for this username
    mikrotikWrite($socket, '/ppp/secret/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, ''); // End sentence

    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 5;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $parsed = mikrotikParseUsers($allWords);
    if (empty($parsed)) {
        mikrotikLog($routerId, 'UPDATE_SECRET', $username, 'failed', "Secret not found on router");
        return ['success' => false, 'message' => 'Secret not found'];
    }

    $id = $parsed[0]['.id'];

    mikrotikWrite($socket, '/ppp/secret/set');
    mikrotikWrite($socket, '=.id=' . $id);

    if (isset($data['name']))
        mikrotikWrite($socket, '=name=' . $data['name']);
    if (isset($data['password']))
        mikrotikWrite($socket, '=password=' . $data['password']);
    if (isset($data['profile']))
        mikrotikWrite($socket, '=profile=' . $data['profile']);
    if (isset($data['service']))
        mikrotikWrite($socket, '=service=' . $data['service']);
    if (isset($data['disabled']))
        mikrotikWrite($socket, '=disabled=' . $data['disabled']);

    mikrotikWrite($socket, ''); // End sentence

    $response = mikrotikReadSentence($socket);

    foreach ($response as $word) {
        if ($word === '!done') {
            mikrotikLog($routerId, 'UPDATE_SECRET', $username, 'success', "Updated properties: " . implode(', ', array_keys($data)));
            return ['success' => true, 'message' => 'Secret updated successfully'];
        }
        if (strpos($word, '!trap') === 0) {
            $message = 'Unknown error';
            foreach ($response as $w) {
                if (strpos($w, '=message=') === 0) {
                    $message = substr($w, 9);
                    break;
                }
            }
            mikrotikLog($routerId, 'UPDATE_SECRET', $username, 'failed', $message);
            return ['success' => false, 'message' => $message];
        }
    }

    mikrotikLog($routerId, 'UPDATE_SECRET', $username, 'failed', 'Unknown response from router');
    return ['success' => false, 'message' => 'Unknown response'];
}

// Delete PPPoE Secret
function mikrotikDeleteSecret($username, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        $msg = 'Cannot connect to MikroTik router #' . ($routerId ?: 'Default');
        mikrotikLog($routerId, 'DELETE_SECRET', $username, 'failed', $msg);
        return ['success' => false, 'message' => $msg];
    }

    // First find the .id for this username
    mikrotikWrite($socket, '/ppp/secret/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, ''); // End sentence

    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 5;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $parsed = mikrotikParseUsers($allWords);
    if (empty($parsed)) {
        mikrotikLog($routerId, 'DELETE_SECRET', $username, 'failed', "Secret not found on router");
        return ['success' => false, 'message' => 'Secret not found'];
    }

    $id = $parsed[0]['.id'];

    mikrotikWrite($socket, '/ppp/secret/remove');
    mikrotikWrite($socket, '=.id=' . $id);
    mikrotikWrite($socket, ''); // End sentence

    $response = mikrotikReadSentence($socket);
    foreach ($response as $word) {
        if ($word === '!done') {
            mikrotikLog($routerId, 'DELETE_SECRET', $username, 'success', "Successfully removed secret from router");
            return ['success' => true, 'message' => 'Secret removed successfully'];
        }
        if (strpos($word, '!trap') === 0) {
            $message = 'Unknown error';
            foreach ($response as $w) {
                if (strpos($w, '=message=') === 0) {
                    $message = substr($w, 9);
                    break;
                }
            }
            mikrotikLog($routerId, 'DELETE_SECRET', $username, 'failed', $message);
            return ['success' => false, 'message' => $message];
        }
    }

    mikrotikLog($routerId, 'DELETE_SECRET', $username, 'failed', 'Unknown response from router');
    return ['success' => false, 'message' => 'Unknown response'];
}


// Remove Active PPPoE Session (kick user)
function mikrotikRemoveActivePppoe($username, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return false;
    }

    // First find the active session by username
    mikrotikWrite($socket, '/ppp/active/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, ''); // End sentence
    
    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    // Parse to find the internal .id
    $sessions = [];
    $currentSession = [];

    foreach ($allWords as $word) {
        if ($word === '!done') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
            }
            break;
        }

        if ($word === '!re') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
                $currentSession = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentSession[$parts[0]] = $parts[1];
            }
        }
    }

    if (empty($sessions)) {
        return false; // User not currently connected
    }

    $activeId = $sessions[0]['.id'] ?? null;
    if (!$activeId) {
        return false;
    }

    // Now remove the active session by .id
    mikrotikWrite($socket, '/ppp/active/remove');
    mikrotikWrite($socket, '=.id=' . $activeId);
    mikrotikWrite($socket, ''); // End sentence

    // Read response
    $done = false;
    $timeout = time() + 5;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    return true;
}

// Get Active PPPoE Sessions (users currently connected)
function mikrotikGetActiveSessions()
{
    $socket = getMikrotikConnection();
    if (!$socket) {
        return [];
    }

    mikrotikWrite($socket, '/ppp/active/print');
    mikrotikWrite($socket, ''); // End sentence

    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 30; // 30 second timeout for large user lists

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) {
            break;
        }

        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    // Parse active sessions
    $sessions = [];
    $currentSession = [];

    foreach ($allWords as $word) {
        if ($word === '!done') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
            }
            break;
        }

        if ($word === '!re') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
                $currentSession = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentSession[$parts[0]] = $parts[1];
            }
        }
    }

    return $sessions;
}

// Get single active PPPoE Session details (for uptime and bytes)
function mikrotikGetActiveSessionByUsername($username, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return null;
    }

    mikrotikWrite($socket, '/ppp/active/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, ''); // End sentence
    
    // Read ALL sentences until !done
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    // Parse active session
    $sessions = [];
    $currentSession = [];

    foreach ($allWords as $word) {
        if ($word === '!done') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
            }
            break;
        }

        if ($word === '!re') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
                $currentSession = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentSession[$parts[0]] = $parts[1];
            }
        }
    }

    if (!empty($sessions)) {
        return $sessions[0];
    }
    return null;
}

// Get byte usage from the dynamic PPPoE interface directly since /ppp/active drops this data
function mikrotikGetInterfaceBytesByUsername($username, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return null; // Failed connection
    }

    mikrotikWrite($socket, '/interface/print');
    mikrotikWrite($socket, '?name=<pppoe-' . $username . '>');
    mikrotikWrite($socket, '');
    
    $allWords = [];
    $done = false;
    $timeout = time() + 5;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') { $done = true; break; }
        }
    }
    
    $sessions = [];
    $currentSession = [];
    foreach ($allWords as $word) {
        if ($word === '!done') {
            if (!empty($currentSession)) $sessions[] = $currentSession;
            break;
        }
        if ($word === '!re') {
            if (!empty($currentSession)) {
                $sessions[] = $currentSession;
                $currentSession = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentSession[$parts[0]] = $parts[1];
            }
        }
    }
    
    if (!empty($sessions)) {
        return $sessions[0];
    }
    return null;
}

function mikrotikGetProfiles()
{
    $socket = getMikrotikConnection();
    if (!$socket) {
        return [];
    }

    logActivity('MIKROTIK_API', "Fetching PPPoE profiles");

    // Send print command
    mikrotikWrite($socket, '/ppp/profile/print');

    // End sentence
    mikrotikWrite($socket, '');

    // Read ALL sentences until !done (MikroTik sends multiple sentences)
    $allWords = [];
    $done = false;
    $timeout = time() + 10; // 10 second timeout

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) {
            break;
        }

        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $profiles = mikrotikParseProfiles($allWords);

    return $profiles;
}

function mikrotikParseProfiles($response)
{
    // $response is now an array of words from binary protocol
    // Format: =key=value (e.g., =name=default)
    $profiles = [];
    $currentProfile = [];

    foreach ($response as $word) {
        if ($word === '!done') {
            if (!empty($currentProfile)) {
                $profiles[] = $currentProfile;
                $currentProfile = [];
            }
            break;
        }

        if ($word === '!re') {
            if (!empty($currentProfile)) {
                $profiles[] = $currentProfile;
                $currentProfile = [];
            }
        } elseif (strpos($word, '=') === 0) {
            // Format: =key=value, so remove first '=' then split
            $word = substr($word, 1); // Remove leading '='
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentProfile[$parts[0]] = $parts[1];
            }
        }
    }

    return $profiles;
}

// Get MikroTik Hotspot Servers
function mikrotikGetHotspotServers()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/ip/hotspot/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $servers = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re') {
            if (!empty($current)) {
                $servers[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $servers;
}

// Get MikroTik Hotspot User Profiles
function mikrotikGetHotspotProfiles($routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return [];
    }

    // Get hotspot user profiles
    mikrotikWrite($socket, '/ip/hotspot/user/profile/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $profiles = [];
    $currentProfile = [];

    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($currentProfile)) {
                // Ensure default keys
                $currentProfile['name'] = $currentProfile['name'] ?? '';
                $currentProfile['comment'] = $currentProfile['comment'] ?? '';
                $currentProfile['shared-users'] = $currentProfile['shared-users'] ?? '1';
                $currentProfile['rate-limit'] = $currentProfile['rate-limit'] ?? '';
                $currentProfile['.id'] = $currentProfile['.id'] ?? '';

                $profiles[] = $currentProfile;
                $currentProfile = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentProfile[$parts[0]] = $parts[1];
            }
        }
    }

    return $profiles;
}

// Add MikroTik Hotspot User with Mikhmon Metadata support
function mikrotikAddHotspotUser($username, $password, $profile = 'default', $extraData = [], $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return false;
    }

    // Add hotspot user
    mikrotikWrite($socket, '/ip/hotspot/user/add');
    mikrotikWrite($socket, '=name=' . $username);
    mikrotikWrite($socket, '=password=' . $password);
    mikrotikWrite($socket, '=profile=' . $profile);

    // Add extra parameters ONLY if they have values
    if (!empty($extraData['server']) && $extraData['server'] !== 'all') {
        mikrotikWrite($socket, '=server=' . $extraData['server']);
    }
    if (!empty($extraData['limit-uptime'])) {
        mikrotikWrite($socket, '=limit-uptime=' . $extraData['limit-uptime']);
    }
    if (!empty($extraData['limit-bytes-total'])) {
        mikrotikWrite($socket, '=limit-bytes-total=' . $extraData['limit-bytes-total']);
    }

    // Mikhmon Style Comment
    $comment = $extraData['comment'] ?? "parent:{$profile}";
    if (!empty($comment)) {
        mikrotikWrite($socket, '=comment=' . $comment);
    }

    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);

    // Check for success (no !trap error)
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0) {
            return false;
        }
    }

    return true;
}

// Delete MikroTik Hotspot User
function mikrotikDeleteHotspotUser($username, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return false;
    }

    // Find user first
    mikrotikWrite($socket, '/ip/hotspot/user/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    // Find the .id
    $userId = null;
    foreach ($allWords as $word) {
        if (strpos($word, '=.id=') === 0) {
            $userId = substr($word, 5);
            break;
        }
    }

    if (!$userId) {
        return false; // User not found
    }

    // Remove user
    mikrotikWrite($socket, '/ip/hotspot/user/remove');
    mikrotikWrite($socket, '=.id=' . $userId);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);

    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0) {
            return false;
        }
    }

    return true;
}

// Toggle Hotspot User (Enable/Disable)
function mikrotikToggleHotspotUser($username, $status)
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return false;

    // Find user first
    mikrotikWrite($socket, '/ip/hotspot/user/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 5;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    // Find the .id
    $userId = null;
    foreach ($allWords as $word) {
        if (strpos($word, '=.id=') === 0) {
            $userId = substr($word, 5);
            break;
        }
    }

    if (!$userId) {
        return false;
    }

    // Toggle
    mikrotikWrite($socket, '/ip/hotspot/user/set');
    mikrotikWrite($socket, '=.id=' . $userId);
    mikrotikWrite($socket, '=disabled=' . ($status === 'enable' ? 'no' : 'yes'));
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);

    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0)
            return false;
    }

    return true;
}

// Get MikroTik Hotspot Users
function mikrotikGetHotspotUsers($routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) {
        return [];
    }

    // Get hotspot users
    mikrotikWrite($socket, '/ip/hotspot/user/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    // Do NOT fclose() — this is a shared persistent connection

    $users = [];
    $currentUser = [];

    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($currentUser)) {
                // Ensure default keys
                $currentUser['name'] = $currentUser['name'] ?? '';
                $currentUser['profile'] = $currentUser['profile'] ?? 'default';
                $currentUser['comment'] = $currentUser['comment'] ?? '';
                $currentUser['limit-uptime'] = $currentUser['limit-uptime'] ?? '∞';
                $currentUser['limit-bytes-total'] = $currentUser['limit-bytes-total'] ?? 0;
                $currentUser['uptime'] = $currentUser['uptime'] ?? '0s';
                $currentUser['bytes-in'] = $currentUser['bytes-in'] ?? 0;
                $currentUser['bytes-out'] = $currentUser['bytes-out'] ?? 0;

                $users[] = $currentUser;
                $currentUser = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $currentUser[$parts[0]] = $parts[1];
            }
        }
    }

    return $users;
}
// Update MikroTik Hotspot User
function mikrotikUpdateHotspotUser($id, $data, $routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket)
        return false;

    mikrotikWrite($socket, '/ip/hotspot/user/set');
    mikrotikWrite($socket, '=.id=' . $id);
    if (isset($data['name']))
        mikrotikWrite($socket, '=name=' . $data['name']);
    if (isset($data['password']))
        mikrotikWrite($socket, '=password=' . $data['password']);
    if (isset($data['profile']))
        mikrotikWrite($socket, '=profile=' . $data['profile']);
    if (isset($data['limit-uptime']))
        mikrotikWrite($socket, '=limit-uptime=' . $data['limit-uptime']);
    if (isset($data['limit-bytes-total']))
        mikrotikWrite($socket, '=limit-bytes-total=' . $data['limit-bytes-total']);
    if (isset($data['comment']))
        mikrotikWrite($socket, '=comment=' . $data['comment']);
    if (isset($data['disabled']))
        mikrotikWrite($socket, '=disabled=' . $data['disabled']);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);
    // Do NOT fclose() — this is a shared persistent connection
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0)
            return false;
    }
    return true;
}

// Get Active Hotspot Users
function mikrotikGetHotspotActive($routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/ip/hotspot/active/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }
    // Do NOT fclose() — this is a shared persistent connection

    $active = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($current)) {
                $current['user'] = $current['user'] ?? '';
                $current['address'] = $current['address'] ?? '';
                $current['uptime'] = $current['uptime'] ?? '0s';

                $active[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $active;
}

// Update Hotspot Profile
function mikrotikUpdateHotspotProfile($id, $data)
{
    global $mikrotikLastError;
    $mikrotikLastError = '';
    
    $socket = getMikrotikConnection();
    if (!$socket) {
        $mikrotikLastError = 'Could not connect to Mikrotik.';
        return false;
    }

    mikrotikWrite($socket, '/ip/hotspot/user/profile/set');
    mikrotikWrite($socket, '=.id=' . $id);
    if (isset($data['name']))
        mikrotikWrite($socket, '=name=' . $data['name']);
    if (isset($data['shared-users']))
        mikrotikWrite($socket, '=shared-users=' . $data['shared-users']);
    if (isset($data['rate-limit']))
        mikrotikWrite($socket, '=rate-limit=' . $data['rate-limit']);
    if (isset($data['keepalive-timeout']))
        mikrotikWrite($socket, '=keepalive-timeout=' . $data['keepalive-timeout']);
    if (isset($data['idle-timeout']))
        mikrotikWrite($socket, '=idle-timeout=' . $data['idle-timeout']);
    if (isset($data['address-pool']))
        mikrotikWrite($socket, '=address-pool=' . $data['address-pool']);
    if (isset($data['parent-queue']))
        mikrotikWrite($socket, '=parent-queue=' . $data['parent-queue']);
    if (isset($data['on-login']))
        mikrotikWrite($socket, '=on-login=' . $data['on-login']);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0) {
            foreach ($response as $w) {
                if (strpos($w, '=message=') === 0) {
                    $mikrotikLastError = substr($w, 9);
                    break;
                }
            }
            if (empty($mikrotikLastError)) $mikrotikLastError = 'Mikrotik side error (Trap on Update)';
            return false;
        }
    }
    return true;
}

// Global to store last Mikrotik error
$mikrotikLastError = '';

function mikrotikGetLastError() {
    global $mikrotikLastError;
    return $mikrotikLastError;
}

// Add Hotspot Profile
function mikrotikAddHotspotProfile($data)
{
    global $mikrotikLastError;
    $mikrotikLastError = '';
    
    $socket = getMikrotikConnection();
    if (!$socket) {
        $mikrotikLastError = 'Could not connect to Mikrotik.';
        return false;
    }

    mikrotikWrite($socket, '/ip/hotspot/user/profile/add');
    if (isset($data['name']))
        mikrotikWrite($socket, '=name=' . $data['name']);
    if (isset($data['shared-users']))
        mikrotikWrite($socket, '=shared-users=' . $data['shared-users']);
    if (isset($data['rate-limit']))
        mikrotikWrite($socket, '=rate-limit=' . $data['rate-limit']);
    if (isset($data['keepalive-timeout']))
        mikrotikWrite($socket, '=keepalive-timeout=' . $data['keepalive-timeout']);
    if (isset($data['idle-timeout']))
        mikrotikWrite($socket, '=idle-timeout=' . $data['idle-timeout']);
    if (isset($data['address-pool']))
        mikrotikWrite($socket, '=address-pool=' . $data['address-pool']);
    if (isset($data['parent-queue']))
        mikrotikWrite($socket, '=parent-queue=' . $data['parent-queue']);
    if (isset($data['on-login']))
        mikrotikWrite($socket, '=on-login=' . $data['on-login']);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0) {
            // Extract message if available
            foreach ($response as $w) {
                if (strpos($w, '=message=') === 0) {
                    $mikrotikLastError = substr($w, 9);
                    break;
                }
            }
            if (empty($mikrotikLastError)) $mikrotikLastError = 'Mikrotik side error (Trap)';
            return false;
        }
    }
    return true;
}

// Delete Hotspot Profile
function mikrotikDeleteHotspotProfile($id)
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return false;

    mikrotikWrite($socket, '/ip/hotspot/user/profile/remove');
    mikrotikWrite($socket, '=.id=' . $id);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);
    fclose($socket);
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0)
            return false;
    }
    return true;
}

// Generate Mikhmon v3-style on-login script
// Mikhmon v3 format: on-login script stores comma-separated values:
// index[0]=script, [1]=script, [2]=price, [3]=validity, [4]=sellingPrice, [5]=script, [6]=lockUser

function generateHotspotExpiryScript($mode, $price = 0, $validity = '', $sellingPrice = 0, $lockUser = 'disable', $limitUptime = '')
{
    // ULTRA STABLE ROS 7 SCRIPT:
    // Added 2s delay and extra variable safety for RouterOS v7.
    // Uses the Mikhmon v3 format for appending the activation timestamp.
    $script = ':delay 2s; :local u "$user"; :local d [/system clock get date]; :local t [/system clock get time]; /ip hotspot user { :local id [find name=$u]; :if ([:len $id] > 0) do={ :local c [get $id comment]; :if (!([:tostr $c] ~ " / ")) do={ set $id comment=($c . " / " . $d . " " . $t); :log info "GEMBOK: Updated $u" } } }';

    $price = (int) $price;
    $sellingPrice = (int) $sellingPrice;

    // Mikhmon v3 indices for parseMikhmonOnLogin:
    // [0]=script, [1]=mode, [2]=price, [3]=validity, [4]=sellingPrice, [5]=datalimit, [6]=timelimit, [7]=lockUser
    $metadata = '# ,' . $mode . ',' . $price . ',' . $validity . ',' . $sellingPrice . ',0,' . $limitUptime . ',' . $lockUser;
    
    return $script . '; ' . $metadata;
}


// Get MikroTik System Resource (CPU, Memory, Uptime, Board Name, etc.)
function mikrotikGetSystemResource()
{
    $socket = getMikrotikConnection();
    if (!$socket) {
        return [
            'board-name' => '-',
            'cpu-load' => 0,
            'free-memory' => 0,
            'total-memory' => 0,
            'uptime' => '-',
            'version' => '-',
            'architecture-name' => '-',
        ];
    }

    mikrotikWrite($socket, '/system/resource/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $resource = [];
    foreach ($allWords as $word) {
        if (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $resource[$parts[0]] = $parts[1];
            }
        }
    }

    return [
        'board-name' => $resource['board-name'] ?? '-',
        'cpu-load' => (int) ($resource['cpu-load'] ?? 0),
        'free-memory' => (int) ($resource['free-memory'] ?? 0),
        'total-memory' => (int) ($resource['total-memory'] ?? 0),
        'uptime' => $resource['uptime'] ?? '-',
        'version' => $resource['version'] ?? '-',
        'architecture-name' => $resource['architecture-name'] ?? '-',
    ];
}

// Get list of MikroTik interfaces
function mikrotikGetInterfaces()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/interface/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $interfaces = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re') {
            if (!empty($current)) {
                $interfaces[] = $current;
            }
            $current = [];
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $current[$parts[0]] = $parts[1];
            }
        }
    }
    if (!empty($current)) {
        $interfaces[] = $current;
    }

    return $interfaces;
}

// Monitor traffic on a specific interface (one-shot read)
function mikrotikMonitorTraffic($interfaceName)
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return ['tx' => 0, 'rx' => 0];

    mikrotikWrite($socket, '/interface/monitor-traffic');
    mikrotikWrite($socket, '=interface=' . $interfaceName);
    mikrotikWrite($socket, '=once=');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $data = [];
    foreach ($allWords as $word) {
        if (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $data[$parts[0]] = $parts[1];
            }
        }
    }

    return [
        'tx' => (int) ($data['tx-bits-per-second'] ?? 0),
        'rx' => (int) ($data['rx-bits-per-second'] ?? 0),
    ];
}

// Get Hotspot Log entries from MikroTik
function mikrotikGetHotspotLog($limit = 20)
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/log/print');
    mikrotikWrite($socket, '?topics=hotspot,info,debug');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;

    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $logs = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re') {
            if (!empty($current)) {
                $logs[] = $current;
            }
            $current = [];
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $current[$parts[0]] = $parts[1];
            }
        }
    }
    if (!empty($current)) {
        $logs[] = $current;
    }

    // Return last N entries in reverse order (newest first)
    $logs = array_reverse($logs);
    return array_slice($logs, 0, $limit);
}

// Get MikroTik Address Pools
function mikrotikGetAddressPools()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/ip/pool/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $pools = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($current)) {
                $pools[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $pools;
}

// Get MikroTik Parent Queues
function mikrotikGetParentQueues()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/queue/simple/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $queues = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($current)) {
                $queues[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $queues;
}

// Record Hotspot Sale in Database
function recordHotspotSale($username, $profile, $price, $sellingPrice, $prefix = '', $salesUserId = null, $validity = null, $timelimit = null, $routerId = 0)
{
    $data = [
        'username' => sanitize($username),
        'profile' => sanitize($profile),
        'price' => (float) $price,
        'selling_price' => (float) $sellingPrice,
        'validity' => sanitize($validity),
        'timelimit' => sanitize($timelimit),
        'prefix' => sanitize($prefix),
        'sales_user_id' => $salesUserId,
        'router_id' => (int) $routerId,
        'created_at' => date('Y-m-d H:i:s')
    ];

    try {
        return insert('hotspot_sales', $data);
    } catch (Exception $e) {
        logError("Failed to record hotspot sale: " . $e->getMessage());
        return false;
    }
}

// Kick (remove) an active hotspot user session
function mikrotikKickHotspotUser($username)
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return false;

    // First find the session .id
    mikrotikWrite($socket, '/ip/hotspot/active/print');
    mikrotikWrite($socket, '?user=' . $username);
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 5;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $sessionId = null;
    foreach ($allWords as $word) {
        if (strpos($word, '=.id=') === 0) {
            $sessionId = substr($word, 5);
            break;
        }
    }

    if (!$sessionId)
        return false;

    // Remove the session
    mikrotikWrite($socket, '/ip/hotspot/active/remove');
    mikrotikWrite($socket, '=.id=' . $sessionId);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0)
            return false;
    }
    return true;
}

// Get MikroTik Hotspot Cookies
function mikrotikGetHotspotCookies()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/ip/hotspot/cookie/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $cookies = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($current)) {
                $cookies[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $cookies;
}

// Delete a hotspot cookie
function mikrotikDeleteHotspotCookie($id)
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return false;

    mikrotikWrite($socket, '/ip/hotspot/cookie/remove');
    mikrotikWrite($socket, '=.id=' . $id);
    mikrotikWrite($socket, '');

    $response = mikrotikReadSentence($socket);
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0)
            return false;
    }
    return true;
}

// Get MikroTik Hotspot Hosts (connected devices)
function mikrotikGetHotspotHosts()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/ip/hotspot/host/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $hosts = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($current)) {
                $hosts[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $hosts;
}

// Get MikroTik System Schedulers
function mikrotikGetSchedulers()
{
    $socket = getMikrotikConnection();
    if (!$socket)
        return [];

    mikrotikWrite($socket, '/system/scheduler/print');
    mikrotikWrite($socket, '');

    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words))
            break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }

    $schedulers = [];
    $current = [];
    foreach ($allWords as $word) {
        if ($word === '!re' || $word === '!done') {
            if (!empty($current)) {
                $schedulers[] = $current;
                $current = [];
            }
        } elseif (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2)
                $current[$parts[0]] = $parts[1];
        }
    }
    return $schedulers;
}

// Get MikroTik Resource
function mikrotikGetResource() {
    $socket = getMikrotikConnection();
    if (!$socket) {
        return null;
    }
    
    mikrotikWrite($socket, '/system/resource/print');
    mikrotikWrite($socket, '');
    
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }
    
    $resource = [];
    foreach ($allWords as $word) {
        if ($word === '!re') {
            continue;
        }
        if (strpos($word, '=') === 0) {
            $word = substr($word, 1);
            $parts = explode('=', $word, 2);
            if (count($parts) === 2) {
                $resource[$parts[0]] = $parts[1];
            }
        }
    }
    
    return $resource;
}

// Ping from MikroTik
function mikrotikPing($target, $count = 4) {
    $socket = getMikrotikConnection();
    if (!$socket) {
        return null;
    }
    
    mikrotikWrite($socket, '/ping');
    mikrotikWrite($socket, '=address=' . $target);
    mikrotikWrite($socket, '=count=' . (int)$count);
    mikrotikWrite($socket, '');
    
    $allWords = [];
    $done = false;
    $timeout = time() + 15;
    
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }
    
    $sent = 0;
    $received = 0;
    $lost = 0;
    $latencies = [];
    
    foreach ($allWords as $word) {
        if (strpos($word, '=sent=') === 0) {
            $sent = (int)substr($word, 6);
        } elseif (strpos($word, '=received=') === 0) {
            $received = (int)substr($word, 10);
        } elseif (strpos($word, '=packet-loss=') === 0) {
            $lost = (int)substr($word, 13);
        } elseif (strpos($word, '=time=') === 0) {
            $latencies[] = (float)substr($word, 6);
        }
    }
    
    $avg = null;
    if (!empty($latencies)) {
        $avg = array_sum($latencies) / count($latencies);
    }
    
    return [
        'sent' => $sent,
        'received' => $received,
        'loss' => $lost,
        'avg' => $avg
    ];
}

// Remove Active Session by Name
function mikrotikRemoveActiveSessionByName($username) {
    $socket = getMikrotikConnection();
    if (!$socket) {
        return false;
    }
    
    mikrotikWrite($socket, '/ppp/active/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, '');
    
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') {
                $done = true;
                break;
            }
        }
    }
    
    $sessionId = null;
    foreach ($allWords as $word) {
        if (strpos($word, '=.id=') === 0) {
            $sessionId = substr($word, 5);
            break;
        }
    }
    
    if (!$sessionId) {
        return false;
    }
    
    mikrotikWrite($socket, '/ppp/active/remove');
    mikrotikWrite($socket, '=.id=' . $sessionId);
    mikrotikWrite($socket, '');
    
    $response = mikrotikReadSentence($socket);
    
    foreach ($response as $word) {
        if (strpos($word, '!trap') === 0) {
            return false;
        }
    }
    
    return true;
}

function mikrotikGetSecretByName($username) {
    $socket = getMikrotikConnection();
    if (!$socket) return null;
    
    mikrotikWrite($socket, '/ppp/secret/print');
    mikrotikWrite($socket, '?name=' . $username);
    mikrotikWrite($socket, '');
    
    $allWords = [];
    $done = false;
    $timeout = time() + 10;
    while (!$done && time() < $timeout) {
        $words = mikrotikReadSentence($socket);
        if (empty($words)) break;
        foreach ($words as $word) {
            $allWords[] = $word;
            if ($word === '!done') { $done = true; break; }
        }
    }
    
    $secrets = mikrotikParseUsers($allWords);
    return !empty($secrets) ? $secrets[0] : null;
}

/**
 * Monitor Hotspot users and expire them based on validity
 */
function mikrotikMonitorHotspotExpiry($routerId = null)
{
    $socket = getMikrotikConnection($routerId);
    if (!$socket) return 0;

    $users = mikrotikGetHotspotUsers();
    $profiles = mikrotikGetHotspotProfiles();
    
    // Create profiles index for fast lookup
    $profilesMap = [];
    foreach ($profiles as $p) {
        $profilesMap[$p['name']] = parseMikhmonOnLogin($p['on-login'] ?? '');
    }

    $expiredCount = 0;
    $now = time();

    foreach ($users as $user) {
        $comment = $user['comment'] ?? '';
        $profileName = $user['profile'] ?? 'default';
        $pData = $profilesMap[$profileName] ?? null;

        if (!$pData || $pData['mode'] === 'none') continue;

        // Check for activation timestamp in comment: "Initial / mar/28/2026 12:00:00"
        if (strpos($comment, ' / ') !== false) {
            $parts = explode(' / ', $comment);
            $activationStr = trim(end($parts));
            
            // Expected format from MikroTik: "jan/01/2026 12:00:00"
            $activationTime = strtotime($activationStr);
            if (!$activationTime) continue;

            $validity = $pData['validity'];
            if (empty($validity)) continue;

            // Simple parser for 1d, 3h, 10m etc.
            $durationSec = 0;
            if (preg_match('/(\d+)([dhms])/', $validity, $matches)) {
                $val = (int)$matches[1];
                $unit = $matches[2];
                switch($unit) {
                    case 'd': $durationSec = $val * 86400; break;
                    case 'h': $durationSec = $val * 3600; break;
                    case 'm': $durationSec = $val * 60; break;
                    case 's': $durationSec = $val; break;
                }
            }

            if ($durationSec > 0) {
                $expiryTime = $activationTime + $durationSec;
                if ($now > $expiryTime) {
                    // EXPIRED!
                    $expiredCount++;
                    
                    if ($pData['mode'] === 'remove') {
                        mikrotikDeleteHotspotUser($user['name']);
                        mikrotikKickHotspotUser($user['name']);
                    } elseif ($pData['mode'] === 'notice') {
                        // Just disable or change profile
                        mikrotikToggleHotspotUser($user['name'], 'disable');
                        mikrotikKickHotspotUser($user['name']);
                    } elseif ($pData['mode'] === 'record') {
                        // Simply record and disable
                        mikrotikToggleHotspotUser($user['name'], 'disable');
                        mikrotikKickHotspotUser($user['name']);
                    }
                }
            }
        }
    }

    return $expiredCount;
}
