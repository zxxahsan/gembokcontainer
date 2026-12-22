<?php
/**
 * Database Connection
 */

require_once __DIR__ . '/config.php';

function getDB() {
    static $pdo = null;
    
    // Create logs directory if not exists
    $logDir = __DIR__ . '/../logs/';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0777, true);
    }
    
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
                $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]);
                // Set global SQL mode to non-strict for compatibility
                $pdo->exec("SET sql_mode = ''");
                
                // Auto-Migration for new Voucher Sales Columns
                try {
                    $pdo->exec("ALTER TABLE sales_profile_prices ADD COLUMN validity VARCHAR(50) DEFAULT NULL AFTER selling_price");
                } catch (\Exception $e) {}
                try {
                    $pdo->exec("ALTER TABLE sales_profile_prices ADD COLUMN timelimit VARCHAR(50) DEFAULT NULL AFTER validity");
                } catch (\Exception $e) {}
                try {
                    $pdo->exec("ALTER TABLE hotspot_sales ADD COLUMN validity VARCHAR(50) DEFAULT NULL AFTER profile");
                } catch (\Exception $e) {}
                try {
                    $pdo->exec("ALTER TABLE hotspot_sales ADD COLUMN timelimit VARCHAR(50) DEFAULT NULL AFTER validity");
                } catch (\Exception $e) {}
                try {
                    $pdo->exec("ALTER TABLE hotspot_sales ADD COLUMN status ENUM('active','inactive') DEFAULT 'inactive', ADD COLUMN used_at DATETIME NULL");
                } catch (\Exception $e) {}
                try {
                    $pdo->exec("ALTER TABLE hotspot_sales ADD COLUMN router_id INT DEFAULT 0");
                } catch (\Exception $e) {}

                // Addition: OLT & ONU columns for customers (Robust version-independent schema hardening)
                $pdo->exec("SET sql_mode=''"); // Ensure non-strict mode
                $customerCols = [
                    'identity_number' => "VARCHAR(50) DEFAULT NULL",
                    'pppoe_password' => "VARCHAR(50) DEFAULT NULL",
                    'olt_id' => "INT DEFAULT 0",
                    'onu_sn' => "VARCHAR(50) DEFAULT NULL",
                    'onu_id' => "INT DEFAULT NULL",
                    'olt_pon_port' => "INT DEFAULT NULL",
                    'onu_status' => "VARCHAR(20) DEFAULT 'unknown'",
                    'last_status_change' => "DATETIME DEFAULT NULL",
                    'usage_bytes_in' => "BIGINT DEFAULT 0",
                    'usage_bytes_out' => "BIGINT DEFAULT 0",
                    'usage_last_rx' => "BIGINT DEFAULT 0",
                    'usage_last_tx' => "BIGINT DEFAULT 0",
                    'usage_last_reset' => "DATE DEFAULT NULL",
                    'router_id' => "INT DEFAULT 0",
                    'status' => "VARCHAR(20) DEFAULT 'active'",
                    'qris_unique_code' => "INT DEFAULT NULL"
                ];
                foreach ($customerCols as $col => $def) {
                    try {
                        // Removing 'AFTER' prevents cascading failures if an earlier column fails
                        $pdo->exec("ALTER TABLE customers ADD $col $def");
                    } catch (\Exception $e) { /* Column likely already exists */ }
                }



                // Sales Topups Table
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_topups (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        sales_user_id INT NOT NULL,
                        amount DECIMAL(15,2) NOT NULL,
                        payment_method VARCHAR(20) NOT NULL,
                        payment_reference VARCHAR(100) DEFAULT NULL,
                        status ENUM('pending', 'paid', 'cancelled') DEFAULT 'pending',
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
                    
                    // Add payment_proof to sales_topups
                    $pdo->exec("ALTER TABLE sales_topups ADD COLUMN payment_proof VARCHAR(255) DEFAULT NULL AFTER status");
                } catch (\Exception $e) {}

                // Add payment_proof to invoices
                try {
                    $pdo->exec("ALTER TABLE invoices ADD COLUMN payment_proof VARCHAR(255) DEFAULT NULL AFTER status");
                } catch (\Exception $e) {}

                // Add speed and is_public columns to packages (Webill template compatibility)
                foreach ([
                    'speed' => "VARCHAR(100) DEFAULT NULL",
                    'is_public' => "TINYINT(1) DEFAULT 1"
                ] as $pCol => $pDef) {
                    try {
                        $pdo->exec("ALTER TABLE packages ADD COLUMN $pCol $pDef");
                    } catch (\Exception $e) {}
                }

                // Persistent Login (Remember Me) Table
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS remember_tokens (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_type ENUM('admin', 'sales', 'technician', 'customer') NOT NULL,
                        user_id INT NOT NULL,
                        selector CHAR(12) NOT NULL,
                        hashed_validator CHAR(64) NOT NULL,
                        expires_at DATETIME NOT NULL,
                        UNIQUE KEY (selector)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
                } catch (\Exception $e) {}

                // OLT Configuration Table
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS olt_configs (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(100) NOT NULL,
                        host VARCHAR(100) NOT NULL,
                        port INT DEFAULT 22,
                        username VARCHAR(50) NOT NULL,
                        password VARCHAR(255) NOT NULL,
                        type ENUM('vsol_gpon', 'vsol_epon') DEFAULT 'vsol_gpon',
                        protocol ENUM('ssh', 'telnet') DEFAULT 'ssh',
                        snmp_community VARCHAR(50) DEFAULT 'public',
                        snmp_version ENUM('1', '2c', '3') DEFAULT '2c',
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
                } catch (\Exception $e) {}

                // Addition: Alter existing olt_configs if columns missing
                try {
                    $pdo->exec("ALTER TABLE olt_configs ADD COLUMN IF NOT EXISTS snmp_community VARCHAR(50) DEFAULT 'public' AFTER protocol");
                    $pdo->exec("ALTER TABLE olt_configs ADD COLUMN IF NOT EXISTS snmp_version ENUM('1', '2c', '3') DEFAULT '2c' AFTER snmp_community");
                    $pdo->exec("ALTER TABLE olt_configs ADD COLUMN IF NOT EXISTS enable_password VARCHAR(255) DEFAULT NULL AFTER password");
                } catch (\Exception $e) {}

                // Task Queue Table (GenieACS / Background Sync)
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS task_queue (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        task_type VARCHAR(50) NOT NULL,
                        payload TEXT NOT NULL,
                        status ENUM('pending', 'processing', 'completed', 'failed') DEFAULT 'pending',
                        execute_after DATETIME DEFAULT NULL,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
                } catch (\Exception $e) {}

                // OLT Monitoring Alerts Table
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS olt_alerts (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        olt_id INT NOT NULL,
                        severity ENUM('info', 'warning', 'critical') DEFAULT 'info',
                        message TEXT NOT NULL,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
                } catch (\Exception $e) {}

                // Default Payment Settings
                $defaultSettings = [
                    'ENABLE_TRIPAY_CUSTOMER' => '1',
                    'ENABLE_MANUAL_CUSTOMER' => '1',
                    'ENABLE_TRIPAY_SALES' => '1',
                    'ENABLE_MANUAL_SALES' => '1',
                    'MANUAL_PAYMENT_INFO' => 'Bank BCA: 1234567890 a/n Admin\nBank Mandiri: 0987654321 a/n Admin'
                ];
                foreach ($defaultSettings as $key => $val) {
                    try {
                        $check = $pdo->prepare("SELECT id FROM settings WHERE setting_key = ?");
                        $check->execute([$key]);
                        if (!$check->fetch()) {
                            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, $val]);
                        }
                    } catch (\Exception $e) {}
                }
        } catch (PDOException $e) {
            $logFile = __DIR__ . '/../logs/db_error.log';
            $message = "[" . date('Y-m-d H:i:s') . "] Connection Error: " . $e->getMessage() . "\n";
            file_put_contents($logFile, $message, FILE_APPEND);
            die("Maaf, terjadi kesalahan koneksi database. Silakan coba beberapa saat lagi.");
        }
    }
    
    return $pdo;
}

function query($sql, $params = []) {
    try {
        $pdo = getDB();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        logError("Database Query Error: " . $e->getMessage());
        return false;
    }
}

function fetchAll($sql, $params = []) {
    $stmt = query($sql, $params);
    return $stmt ? $stmt->fetchAll() : [];
}

function fetchOne($sql, $params = []) {
    $stmt = query($sql, $params);
    return $stmt ? $stmt->fetch() : null;
}

function insert($table, $data) {
    $pdo = getDB();
    $columns = array_keys($data);
    $placeholders = array_fill(0, count($columns), '?');
    
    $sql = "INSERT INTO {$table} (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";
    
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($data));
        return $pdo->lastInsertId();
    } catch (PDOException $e) {
        logError("Insert Error: " . $e->getMessage());
        return false;
    }
}

function update($table, $data, $where, $whereParams = []) {
    $pdo = getDB();
    $set = [];
    foreach (array_keys($data) as $column) {
        $set[] = "{$column} = ?";
    }
    
    $sql = "UPDATE {$table} SET " . implode(', ', $set) . " WHERE {$where}";
    $params = array_merge(array_values($data), $whereParams);
    
    try {
        $stmt = $pdo->prepare($sql);
        return $stmt->execute($params);
    } catch (PDOException $e) {
        logError("Update Error: " . $e->getMessage());
        return false;
    }
}

function delete($table, $where, $params = []) {
    $sql = "DELETE FROM {$table} WHERE {$where}";
    $stmt = query($sql, $params);
    return $stmt ? $stmt->rowCount() : false;
}

function tableExists($table) {
    try {
        $pdo = getDB();
        $quoted = $pdo->quote($table);
        $stmt = $pdo->query("SHOW TABLES LIKE {$quoted}");
        return $stmt ? $stmt->rowCount() > 0 : false;
    } catch (PDOException $e) {
        logError("Database Query Error: " . $e->getMessage());
        return false;
    }
}

function beginTransaction() {
    getDB()->beginTransaction();
}

function commit() {
    getDB()->commit();
}

function rollback() {
    getDB()->rollBack();
}
