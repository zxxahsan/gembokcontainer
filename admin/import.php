<?php
/**
 * Import Customers from Excel (.xlsx / .xls) or CSV (Format Webill 12 Kolom + Legacy 9 Kolom)
 */

require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/xlsx.php';
require_once '../includes/qris.php';
requireAdminLogin();

$pageTitle = 'Import Pelanggan';

function parseImportRowsFromUpload($tmpPath, $extension) {
    $rows = [];

    if ($extension === 'xlsx') {
        $rows = parseXlsxRows($tmpPath);
        if (!empty($rows)) {
            return $rows;
        }
        return [];
    }

    if ($extension === 'csv') {
        $content = file_get_contents($tmpPath);
        if ($content === false) {
            throw new RuntimeException('Gagal membaca file CSV.');
        }
        // Strip UTF-8 BOM if present
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (empty($lines)) {
            return [];
        }
        $firstLine = $lines[0] ?? '';
        $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            $hasValue = false;
            foreach ($data as $cell) {
                if (trim((string)$cell) !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if ($hasValue) {
                $rows[] = $data;
            }
        }
        fclose($handle);
        return $rows;
    }

    if ($extension === 'xls') {
        $content = file_get_contents($tmpPath);
        if ($content === false) {
            throw new RuntimeException('Gagal membaca file XLS.');
        }

        // Check if file is actually a ZIP (.xlsx misnamed as .xls)
        if (substr($content, 0, 2) === 'PK') {
            return parseXlsxRows($tmpPath);
        }

        if (strpos($content, '<?xml') !== false || strpos($content, '<Workbook') !== false) {
            $xml = @simplexml_load_string($content);
            if ($xml) {
                $xml->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
                $xmlRows = $xml->xpath('//ss:Worksheet[1]//ss:Table/ss:Row');
                if ($xmlRows) {
                    foreach ($xmlRows as $xRow) {
                        $rowArr = [];
                        $colIdx = 0;
                        foreach ($xRow->Cell as $cell) {
                            $attrs = $cell->attributes('urn:schemas-microsoft-com:office:spreadsheet');
                            if (isset($attrs['Index'])) {
                                $colIdx = max(0, ((int)$attrs['Index']) - 1);
                            }
                            $rowArr[$colIdx] = isset($cell->Data) ? (string)$cell->Data : '';
                            $colIdx++;
                        }
                        if (!empty($rowArr)) {
                            $maxIdx = max(array_keys($rowArr));
                            $normalized = [];
                            for ($i = 0; $i <= $maxIdx; $i++) {
                                $normalized[] = $rowArr[$i] ?? '';
                            }
                            $rows[] = $normalized;
                        }
                    }
                }
                return $rows;
            }
        }

        // Fallback: tab-separated text
        $lines = preg_split("/\r\n|\n|\r/", $content);
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $rows[] = (strpos($trimmed, "\t") !== false) ? explode("\t", $trimmed) : str_getcsv($trimmed);
            }
        }
        return $rows;
    }

    throw new RuntimeException('Format file tidak didukung! Gunakan XLSX, XLS, atau CSV.');
}

function detectColumnMapping(array $headerRow) {
    $aliases = [
        'name' => ['nama', 'name', 'nama pelanggan'],
        'identity_number' => ['nomor identitas / ktp', 'nomor identitas', 'no ktp', 'ktp', 'nik', 'identitas'],
        'phone' => ['no hp', 'no. hp', 'hp', 'telepon', 'no telepon', 'phone', 'whatsapp', 'no wa'],
        'pppoe_username' => ['pppoe username', 'username pppoe', 'username', 'pppoe', 'pppoe user'],
        'package' => ['paket', 'package', 'nama paket', 'paket langganan'],
        'status' => ['status', 'status layanan'],
        'isolation_date' => ['tgl isolir', 'tanggal isolir', 'isolation date', 'isolir'],
        'address' => ['alamat', 'address'],
        'maps' => ['titik maps', 'maps', 'koordinat', 'lokasi', 'lat long'],
        'lat' => ['latitude', 'lat'],
        'lng' => ['longitude', 'lng', 'lon'],
        'onu_sn' => ['onu sn', 'sn onu', 'sn', 'serial number'],
        'password' => ['password', 'pppoe password', 'password pppoe', 'sandi'],
        'billing_status' => ['status tagihan', 'tagihan', 'invoice status', 'status bayar']
    ];

    $map = [];
    foreach ($headerRow as $idx => $rawHeader) {
        $norm = strtolower(trim(preg_replace('/\s+/', ' ', (string)$rawHeader)));
        foreach ($aliases as $field => $names) {
            if (in_array($norm, $names, true) && !isset($map[$field])) {
                $map[$field] = $idx;
                break;
            }
        }
    }

    // Fallback positional mapping if header names aren't recognized
    if (!isset($map['name']) && !isset($map['pppoe_username'])) {
        if (count($headerRow) >= 10) {
            // Webill 12-column positional order
            return [
                'name' => 0,
                'identity_number' => 1,
                'phone' => 2,
                'pppoe_username' => 3,
                'package' => 4,
                'status' => 5,
                'isolation_date' => 6,
                'address' => 7,
                'maps' => 8,
                'onu_sn' => 9,
                'password' => 10,
                'billing_status' => 11
            ];
        }
        // Legacy 9-column positional order
        return [
            'name' => 0,
            'phone' => 1,
            'pppoe_username' => 2,
            'package' => 3,
            'status' => 4,
            'isolation_date' => 5,
            'address' => 6,
            'lat' => 7,
            'lng' => 8
        ];
    }

    return $map;
}

// Handle import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['importFile'])) {
    if (isset($_POST['csrf_token']) && !verifyCsrfToken($_POST['csrf_token'])) {
        setFlash('error', 'Sesi tidak valid (CSRF). Silakan muat ulang halaman dan coba lagi.');
        redirect('import.php');
    }

    $file = $_FILES['importFile'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        setFlash('error', 'Gagal mengupload file import.');
        redirect('import.php');
    }

    $filename = strtolower($file['name']);
    $extension = pathinfo($filename, PATHINFO_EXTENSION);
    $updateExisting = isset($_POST['update_existing']) && $_POST['update_existing'] === '1';

    $successCount = 0;
    $updatedCount = 0;
    $errorCount = 0;
    $errors = [];

    try {
        $allRows = parseImportRowsFromUpload($file['tmp_name'], $extension);
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
        redirect('import.php');
    }

    if (count($allRows) < 2) {
        setFlash('error', 'File kosong atau hanya berisi baris header tanpa data pelanggan.');
        redirect('import.php');
    }

    $headerRow = array_shift($allRows);
    $colMap = detectColumnMapping($headerRow);

    $getVal = function ($row, $field) use ($colMap) {
        if (!isset($colMap[$field])) {
            return '';
        }
        $idx = $colMap[$field];
        return isset($row[$idx]) ? trim((string)$row[$idx]) : '';
    };

    $currentMonth = date('Y-m');

    foreach ($allRows as $rowNum => $data) {
        $actualRow = $rowNum + 2; // +2 karena baris 1 adalah header

        $name = $getVal($data, 'name');
        $identityNumber = $getVal($data, 'identity_number');
        $phone = normalizePhoneLocal($getVal($data, 'phone'));
        $pppoeUsername = $getVal($data, 'pppoe_username');
        $packageName = $getVal($data, 'package');
        $statusText = $getVal($data, 'status') ?: 'Aktif';
        $isolationDate = $getVal($data, 'isolation_date') ?: '20';
        $address = $getVal($data, 'address');
        $onuSn = $getVal($data, 'onu_sn');
        $pppoePassword = $getVal($data, 'password');
        if ($pppoePassword === '') {
            $pppoePassword = '12345678';
        }
        $billingStatusRaw = strtolower($getVal($data, 'billing_status'));

        // Parse Koordinat (Titik Maps "lat, lng" atau Latitude/Longitude terpisah)
        $lat = null;
        $lng = null;
        $mapsRaw = $getVal($data, 'maps');
        if ($mapsRaw !== '') {
            $parts = preg_split('/[,;]+/', $mapsRaw);
            if (count($parts) >= 2) {
                $latStr = trim($parts[0]);
                $lngStr = trim($parts[1]);
                if (is_numeric($latStr) && is_numeric($lngStr)) {
                    $lat = (string)(float)$latStr;
                    $lng = (string)(float)$lngStr;
                }
            }
        } else {
            $latRaw = str_replace(',', '.', $getVal($data, 'lat'));
            $lngRaw = str_replace(',', '.', $getVal($data, 'lng'));
            if (is_numeric($latRaw) && is_numeric($lngRaw)) {
                $lat = (string)(float)$latRaw;
                $lng = (string)(float)$lngRaw;
            }
        }

        // Validasi field wajib
        if ($name === '' || $phone === '' || $pppoeUsername === '') {
            $errors[] = "Baris {$actualRow}: Data tidak lengkap (Nama, No HP, dan PPPoE Username wajib diisi).";
            $errorCount++;
            continue;
        }

        // Lookup Paket
        $package = null;
        if ($packageName !== '') {
            $package = fetchOne("SELECT id, price FROM packages WHERE LOWER(name) = LOWER(?)", [$packageName]);
            if (!$package) {
                $package = fetchOne("SELECT id, price FROM packages WHERE name LIKE ? LIMIT 1", ["%{$packageName}%"]);
            }
        }

        if (!$package) {
            $errors[] = "Baris {$actualRow}: Paket '{$packageName}' tidak ditemukan di sistem!";
            $errorCount++;
            continue;
        }

        $statusLower = strtolower($statusText);
        $status = ($statusLower === 'isolir' || $statusLower === 'isolated' || $statusLower === 'nonaktif') ? 'isolated' : 'active';

        $isoDay = (int)$isolationDate;
        if ($isoDay < 1 || $isoDay > 28) {
            $isoDay = 20;
        }

        $existing = fetchOne("SELECT id FROM customers WHERE pppoe_username = ?", [$pppoeUsername]);

        if ($existing && !$updateExisting) {
            $errors[] = "Baris {$actualRow}: Pelanggan dengan PPPoE username '{$pppoeUsername}' sudah ada!";
            $errorCount++;
            continue;
        }

        $customerData = [
            'name' => sanitize($name),
            'identity_number' => $identityNumber !== '' ? sanitize($identityNumber) : null,
            'phone' => $phone,
            'package_id' => (int)$package['id'],
            'status' => $status,
            'isolation_date' => $isoDay,
            'address' => sanitize($address),
            'lat' => $lat,
            'lng' => $lng,
            'onu_sn' => $onuSn !== '' ? sanitize($onuSn) : null,
            'pppoe_password' => $pppoePassword,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $customerId = 0;
        if ($existing && $updateExisting) {
            if (update('customers', $customerData, 'id = ?', [$existing['id']])) {
                $customerId = (int)$existing['id'];
                $updatedCount++;
            } else {
                $errors[] = "Baris {$actualRow}: Gagal memperbarui pelanggan '{$pppoeUsername}'!";
                $errorCount++;
                continue;
            }
        } else {
            $customerData['pppoe_username'] = sanitize($pppoeUsername);
            $customerData['portal_password'] = password_hash('1234', PASSWORD_DEFAULT);
            $customerData['created_at'] = date('Y-m-d H:i:s');

            $newId = insert('customers', $customerData);
            if ($newId) {
                $customerId = (int)$newId;
                $successCount++;
            } else {
                $errors[] = "Baris {$actualRow}: Gagal menyimpan pelanggan '{$pppoeUsername}'!";
                $errorCount++;
                continue;
            }
        }

        if ($customerId > 0) {
            // Assign static unique QRIS code
            getOrAssignCustomerQrisUniqueCode($customerId);

            // Sync to onu_locations if lat/lng present
            if ($lat !== null && $lng !== null) {
                $lookupSn = $onuSn !== '' ? sanitize($onuSn) : sanitize($pppoeUsername);
                $existsOnu = fetchOne("SELECT id FROM onu_locations WHERE serial_number = ?", [$lookupSn]);
                $payload = [
                    'name' => sanitize($name),
                    'lat' => (float)$lat,
                    'lng' => (float)$lng,
                    'updated_at' => date('Y-m-d H:i:s')
                ];
                if ($existsOnu) {
                    update('onu_locations', $payload, 'id = ?', [$existsOnu['id']]);
                } else {
                    $payload['serial_number'] = $lookupSn;
                    $payload['created_at'] = date('Y-m-d H:i:s');
                    insert('onu_locations', $payload);
                }
            }

            // Sinkronkan Status Tagihan bulan berjalan jika kolom Status Tagihan diisi (paid / unpaid)
            if (in_array($billingStatusRaw, ['paid', 'unpaid', 'lunas', 'belum lunas'], true)) {
                $invStatus = ($billingStatusRaw === 'paid' || $billingStatusRaw === 'lunas') ? 'paid' : 'unpaid';
                $existingInv = fetchOne(
                    "SELECT id, status FROM invoices WHERE customer_id = ? AND DATE_FORMAT(created_at, '%Y-%m') = ? ORDER BY id DESC LIMIT 1",
                    [$customerId, $currentMonth]
                );

                if ($existingInv) {
                    $invUpdate = [
                        'status' => $invStatus,
                        'updated_at' => date('Y-m-d H:i:s')
                    ];
                    if ($invStatus === 'paid' && $existingInv['status'] !== 'paid') {
                        $invUpdate['paid_at'] = date('Y-m-d H:i:s');
                        $invUpdate['payment_method'] = 'Import';
                    }
                    update('invoices', $invUpdate, 'id = ?', [$existingInv['id']]);
                } else {
                    $dueDate = date('Y-m-') . str_pad((string)$isoDay, 2, '0', STR_PAD_LEFT);
                    $invInsert = [
                        'invoice_number' => generateInvoiceNumber(),
                        'customer_id' => $customerId,
                        'amount' => $package['price'],
                        'status' => $invStatus,
                        'due_date' => $dueDate,
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s')
                    ];
                    if ($invStatus === 'paid') {
                        $invInsert['paid_at'] = date('Y-m-d H:i:s');
                        $invInsert['payment_method'] = 'Import';
                    }
                    insert('invoices', $invInsert);
                }
            }
        }
    }

    if ($errorCount > 0) {
        $importResult = [
            'success' => $successCount,
            'updated' => $updatedCount,
            'failed' => $errorCount,
            'errors' => $errors
        ];
    } else {
        $msg = "Import berhasil! {$successCount} pelanggan baru ditambahkan";
        if ($updatedCount > 0) {
            $msg .= ", {$updatedCount} pelanggan diperbarui";
        }
        $msg .= ".";
        setFlash('success', $msg);
        logActivity('IMPORT_CUSTOMERS', "Imported {$successCount} new, {$updatedCount} updated customers");
        redirect('customers.php');
    }
}

ob_start();
?>

<?php if (isset($importResult)): ?>
<div style="max-width: 900px; margin: 20px auto;">
    <div class="alert alert-warning" style="border-radius: 8px; padding: 20px; box-shadow: 0 4px 15px rgba(0,0,0,0.3);">
        <h4 style="color: #ff9800; font-weight: bold; margin-bottom: 10px;">
            <i class="fas fa-exclamation-triangle"></i> Import Selesai dengan Beberapa Kendala
        </h4>
        <p style="font-size: 1.05rem; margin-bottom: 5px;">
            Pelanggan Baru Di-import: <strong style="color: #4caf50;"><?php echo $importResult['success']; ?></strong> baris.<br>
            <?php if ($importResult['updated'] > 0): ?>
            Pelanggan Diperbarui: <strong style="color: var(--neon-cyan);"><?php echo $importResult['updated']; ?></strong> baris.<br>
            <?php endif; ?>
            Gagal Di-import: <strong style="color: #f44336;"><?php echo $importResult['failed']; ?></strong> baris.
        </p>
        
        <p style="margin-top: 15px; font-weight: bold;">Rincian Error (Baris pada file Excel/CSV):</p>
        <div style="background: rgba(0,0,0,0.5); padding: 15px; border-radius: 8px; max-height: 250px; overflow-y: auto; font-family: 'Courier New', monospace; font-size: 13px; border: 1px solid rgba(255,255,255,0.1);">
            <?php foreach ($importResult['errors'] as $err): ?>
                <div style="color: #ffaaaa; margin-bottom: 6px; border-bottom: 1px dashed rgba(255,255,255,0.1); padding-bottom: 4px;">
                    <i class="fas fa-times-circle" style="margin-right: 5px;"></i> <?php echo htmlspecialchars($err); ?>
                </div>
            <?php endforeach; ?>
        </div>
        
        <div style="margin-top: 20px; display: flex; gap: 10px;">
            <a href="customers.php" class="btn btn-primary"><i class="fas fa-users"></i> Lanjut Lihat Data Pelanggan</a>
            <a href="import.php" class="btn btn-secondary"><i class="fas fa-redo"></i> Coba Import Lagi</a>
        </div>
    </div>
</div>
<?php endif; ?>

<div style="max-width: 900px; margin: 0 auto; padding: 20px;">
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-upload"></i> Import Pelanggan (Format Webill)</h3>
            <a href="customers.php" class="btn btn-secondary btn-sm">
                <i class="fas fa-arrow-left"></i> Kembali
            </a>
        </div>
        
        <p style="margin-bottom: 20px; color: var(--text-secondary);">
            Upload file Excel (<code>.xlsx</code> / <code>.xls</code>) atau CSV sesuai Template Pelanggan Webill.
        </p>
        
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            <div class="form-group">
                <label class="form-label">Pilih File (XLSX / XLS / CSV)</label>
                <input type="file" name="importFile" class="form-control" accept=".xlsx,.xls,.csv" required>
                <small style="color: var(--text-muted);">Mendukung file template Webill (.xlsx) maupun export CSV/XLS.</small>
            </div>

            <div class="form-group">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; color: var(--text-secondary);">
                    <input type="checkbox" name="update_existing" value="1" style="width: 16px; height: 16px;">
                    <span>Update data pelanggan jika <strong>PPPoE Username</strong> sudah terdaftar</span>
                </label>
            </div>
            
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-upload"></i> Upload &amp; Import
                </button>
                <a href="export.php?action=download_template" class="btn btn-secondary" style="border-color: var(--neon-green); color: var(--neon-green);">
                    <i class="fas fa-download"></i> Download Template (.xlsx)
                </a>
                <a href="export.php?action=export_xlsx" class="btn btn-secondary">
                    <i class="fas fa-file-excel"></i> Export Data Saat Ini (.xlsx)
                </a>
            </div>
        </form>
    </div>
    
    <div class="card" style="margin-top: 20px;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-info-circle"></i> Format File Template Pelanggan</h3>
        </div>
        
        <p style="color: var(--text-secondary);">
            Baris pertama harus berupa header kolom berikut (sama persis dengan template Webill):
        </p>
        
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Kolom</th>
                        <th>Deskripsi</th>
                        <th>Contoh</th>
                        <th>Wajib</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>Nama</td><td>Nama lengkap pelanggan</td><td>Budi Santoso</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>Nomor Identitas / KTP</td><td>NIK / KTP pelanggan</td><td>7302011204900001</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>No HP</td><td>Nomor WhatsApp (otomatis ke 08xxx)</td><td>081234567890</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>PPPoE Username</td><td>Username PPPoE di MikroTik</td><td>budi.net01</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>Paket</td><td>Nama paket (harus sama dengan di sistem)</td><td>Paket 20 mbps</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>Status</td><td>Status pelanggan (Aktif / Isolir)</td><td>Aktif</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>Tgl Isolir</td><td>Tanggal isolir (1-28)</td><td>20</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>Alamat</td><td>Alamat lengkap</td><td>Jl. Merdeka No. 10</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>Titik Maps</td><td>Koordinat gabungan (lat, lng)</td><td>-5.29004800, 120.04869000</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>ONU SN</td><td>Serial Number ONU</td><td>ZTEGC1234567</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>Password</td><td>Password PPPoE</td><td>12345678</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>Status Tagihan</td><td>Status invoice bulan berjalan (paid / unpaid)</td><td>paid</td><td><span class="badge badge-info">Opsional</span></td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<style>
.card {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: 12px;
    padding: 20px;
}
.card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    padding-bottom: 15px;
    border-bottom: 1px solid var(--border-color);
}
.card-title {
    font-size: 1.1rem;
    font-weight: 600;
    color: var(--neon-cyan);
    margin: 0;
}
.form-group { margin-bottom: 20px; }
.form-label { display: block; margin-bottom: 8px; font-weight: 600; color: var(--text-secondary); }
.form-control {
    width: 100%;
    padding: 12px;
    background: rgba(255,255,255,0.05);
    border: 1px solid var(--border-color);
    border-radius: 8px;
    color: var(--text-primary);
    font-size: 1rem;
}
.form-control:focus { outline: none; border-color: var(--neon-cyan); }
.btn {
    padding: 10px 20px;
    border: none;
    border-radius: 8px;
    font-size: 0.9rem;
    font-weight: 600;
    cursor: pointer;
    color: #fff;
    background: linear-gradient(135deg, #00f5ff 0%, #bf00ff 100%);
    transition: all 0.3s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 8px;
}
.btn:hover { transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,245,255,0.3); }
.btn-secondary {
    background: transparent;
    border: 1px solid var(--border-color);
    color: var(--text-primary);
}
.btn-secondary:hover { background: rgba(255, 255, 255, 0.05); }
.badge-success { background: var(--neon-green); color: #000; padding: 2px 8px; border-radius: 4px; font-size: 0.75rem; }
.badge-info { background: var(--neon-cyan); color: #000; padding: 2px 8px; border-radius: 4px; font-size: 0.75rem; }
.data-table { width: 100%; border-collapse: collapse; }
.data-table thead { background: var(--bg-secondary); }
.data-table th, .data-table td {
    padding: 12px;
    text-align: left;
    border-bottom: 1px solid var(--border-color);
}
.data-table th {
    font-weight: 600;
    color: var(--text-secondary);
    font-size: 0.85rem;
}
</style>

<?php
$content = ob_get_clean();
require_once '../includes/layout.php';
