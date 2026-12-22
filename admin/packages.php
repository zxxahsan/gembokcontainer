<?php
/**
 * Packages Management
 */

require_once '../includes/auth.php';
require_once '../includes/xlsx.php';
requireAdminLogin();

$pageTitle = 'Paket Internet';

$packageHeaders = [
    'Nama Paket',
    'Kecepatan',
    'Harga (Rp)',
    'Profile Normal',
    'Profile Isolir',
    'Deskripsi',
    'Publik (Ya/Tidak)'
];

function parsePackageImportRows($tmpPath, $extension) {
    if ($extension === 'xlsx') {
        return parseXlsxRows($tmpPath);
    }
    if ($extension === 'csv') {
        $content = file_get_contents($tmpPath);
        if ($content === false) {
            throw new RuntimeException('Gagal membaca file CSV.');
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = preg_split("/\r\n|\n|\r/", $content);
        $firstLine = $lines[0] ?? '';
        $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';
        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            $hasVal = false;
            foreach ($data as $c) {
                if (trim((string)$c) !== '') { $hasVal = true; break; }
            }
            if ($hasVal) $rows[] = $data;
        }
        fclose($handle);
        return $rows;
    }
    if ($extension === 'xls') {
        $content = file_get_contents($tmpPath);
        if ($content !== false && substr($content, 0, 2) === 'PK') {
            return parseXlsxRows($tmpPath);
        }
        if ($content !== false && (strpos($content, '<?xml') !== false || strpos($content, '<Workbook') !== false)) {
            $xml = @simplexml_load_string($content);
            if ($xml) {
                $xml->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
                $rows = [];
                foreach ($xml->xpath('//ss:Worksheet[1]//ss:Table/ss:Row') ?: [] as $xRow) {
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
                        $norm = [];
                        for ($i = 0; $i <= $maxIdx; $i++) $norm[] = $rowArr[$i] ?? '';
                        $rows[] = $norm;
                    }
                }
                return $rows;
            }
        }
    }
    throw new RuntimeException('Format file tidak didukung. Gunakan XLSX, XLS, atau CSV.');
}

function detectPackageColumns(array $headerRow) {
    $aliases = [
        'name' => ['nama paket', 'nama', 'package', 'name'],
        'speed' => ['kecepatan', 'speed', 'bandwidth'],
        'price' => ['harga (rp)', 'harga', 'price', 'tarif'],
        'profile_normal' => ['profile normal', 'profil normal', 'normal profile'],
        'profile_isolir' => ['profile isolir', 'profil isolir', 'isolir profile'],
        'description' => ['deskripsi', 'keterangan', 'description'],
        'is_public' => ['publik (ya/tidak)', 'publik', 'public', 'tampil publik']
    ];
    $map = [];
    foreach ($headerRow as $idx => $raw) {
        $norm = strtolower(trim(preg_replace('/\s+/', ' ', (string)$raw)));
        foreach ($aliases as $field => $names) {
            if (in_array($norm, $names, true) && !isset($map[$field])) {
                $map[$field] = $idx;
                break;
            }
        }
    }
    if (!isset($map['name'])) {
        if (count($headerRow) >= 7) {
            return ['name' => 0, 'speed' => 1, 'price' => 2, 'profile_normal' => 3, 'profile_isolir' => 4, 'description' => 5, 'is_public' => 6];
        }
        return ['name' => 0, 'price' => 1, 'profile_normal' => 2, 'profile_isolir' => 3, 'description' => 4];
    }
    return $map;
}

function buildPackageExportRows() {
    $packagesInfo = fetchAll("SELECT name, speed, price, profile_normal, profile_isolir, description, is_public FROM packages ORDER BY price ASC, name ASC");
    $rows = [];
    foreach ($packagesInfo ?: [] as $p) {
        $priceNum = (float)($p['price'] ?? 0);
        $priceStr = (floor($priceNum) == $priceNum) ? (string)(int)$priceNum : (string)$priceNum;
        $isPub = !isset($p['is_public']) || (int)$p['is_public'] === 1;
        $rows[] = [
            (string)($p['name'] ?? ''),
            (string)($p['speed'] ?? ''),
            $priceStr,
            (string)($p['profile_normal'] ?? ''),
            (string)($p['profile_isolir'] ?? ''),
            (string)($p['description'] ?? ''),
            $isPub ? 'Ya' : 'Tidak'
        ];
    }
    return $rows;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || !verifyCsrfToken($_POST['csrf_token'])) {
        setFlash('error', 'Invalid CSRF token');
        redirect('packages.php');
    }

    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'import_packages':
            case 'import_csv':
                if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
                    $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
                    $updateExisting = isset($_POST['update_existing']) && $_POST['update_existing'] === '1';
                    try {
                        $allRows = parsePackageImportRows($_FILES['file']['tmp_name'], $ext);
                        if (count($allRows) < 2) {
                            setFlash('error', 'File kosong atau hanya berisi header tanpa data paket.');
                            redirect('packages.php');
                        }
                        $headerRow = array_shift($allRows);
                        $colMap = detectPackageColumns($headerRow);
                        $getVal = function ($row, $field) use ($colMap) {
                            if (!isset($colMap[$field])) return '';
                            $idx = $colMap[$field];
                            return isset($row[$idx]) ? trim((string)$row[$idx]) : '';
                        };

                        $inserted = 0;
                        $updated = 0;
                        $skipped = 0;
                        foreach ($allRows as $data) {
                            $name = $getVal($data, 'name');
                            if ($name === '') continue;

                            $speed = $getVal($data, 'speed');
                            $rawPrice = preg_replace('/[^0-9.,]/', '', $getVal($data, 'price'));
                            $rawPrice = str_replace(['.', ','], '', $rawPrice);
                            $price = (float)$rawPrice;
                            $pn = $getVal($data, 'profile_normal') ?: 'default';
                            $pi = $getVal($data, 'profile_isolir') ?: 'isolir';
                            $desc = $getVal($data, 'description');
                            $pubRaw = strtolower($getVal($data, 'is_public'));
                            $isPublic = in_array($pubRaw, ['tidak', 'no', '0', 'false', 'nonaktif'], true) ? 0 : 1;

                            $payload = [
                                'name' => sanitize($name),
                                'speed' => $speed !== '' ? sanitize($speed) : null,
                                'price' => $price,
                                'profile_normal' => sanitize($pn),
                                'profile_isolir' => sanitize($pi),
                                'description' => sanitize($desc),
                                'is_public' => $isPublic
                            ];

                            $existing = fetchOne("SELECT id FROM packages WHERE LOWER(name) = LOWER(?)", [$name]);
                            if ($existing) {
                                if ($updateExisting) {
                                    $payload['updated_at'] = date('Y-m-d H:i:s');
                                    update('packages', $payload, 'id = ?', [$existing['id']]);
                                    $updated++;
                                } else {
                                    $skipped++;
                                }
                            } else {
                                $payload['created_at'] = date('Y-m-d H:i:s');
                                insert('packages', $payload);
                                $inserted++;
                            }
                        }

                        $msg = "Import selesai: {$inserted} paket baru ditambahkan";
                        if ($updated > 0) $msg .= ", {$updated} paket diperbarui";
                        if ($skipped > 0) $msg .= ", {$skipped} paket dilewati (nama sudah ada)";
                        setFlash('success', $msg . '.');
                        logActivity('IMPORT_PACKAGES', "Imported {$inserted} new, {$updated} updated packages");
                    } catch (Exception $e) {
                        setFlash('error', 'Gagal import paket: ' . $e->getMessage());
                    }
                } else {
                    setFlash('error', 'Silakan pilih file XLSX / CSV yang valid.');
                }
                redirect('packages.php');
                break;
            case 'add':
                $data = [
                    'name' => sanitize($_POST['name']),
                    'speed' => isset($_POST['speed']) && trim((string)$_POST['speed']) !== '' ? sanitize($_POST['speed']) : null,
                    'price' => (float)$_POST['price'],
                    'profile_normal' => sanitize($_POST['profile_normal']),
                    'profile_isolir' => sanitize($_POST['profile_isolir']),
                    'description' => sanitize($_POST['description']),
                    'is_public' => isset($_POST['is_public']) ? 1 : 0,
                    'created_at' => date('Y-m-d H:i:s')
                ];
                
                if (insert('packages', $data)) {
                    setFlash('success', 'Paket berhasil ditambahkan');
                    logActivity('ADD_PACKAGE', "Name: {$data['name']}");
                } else {
                    setFlash('error', 'Gagal menambahkan paket');
                }
                redirect('packages.php');
                break;
                
            case 'edit':
                $packageId = (int)$_POST['package_id'];
                $data = [
                    'name' => sanitize($_POST['name']),
                    'speed' => isset($_POST['speed']) && trim((string)$_POST['speed']) !== '' ? sanitize($_POST['speed']) : null,
                    'price' => (float)$_POST['price'],
                    'profile_normal' => sanitize($_POST['profile_normal']),
                    'profile_isolir' => sanitize($_POST['profile_isolir']),
                    'description' => sanitize($_POST['description']),
                    'is_public' => isset($_POST['is_public']) ? 1 : 0,
                    'updated_at' => date('Y-m-d H:i:s')
                ];
                
                if (update('packages', $data, 'id = ?', [$packageId])) {
                    setFlash('success', 'Paket berhasil diperbarui');
                    logActivity('UPDATE_PACKAGE', "ID: {$packageId}");
                } else {
                    setFlash('error', 'Gagal memperbarui paket');
                }
                redirect('packages.php');
                break;
                
            case 'delete':
                $packageId = (int)$_POST['package_id'];
                
                // Check if package has customers
                $customerCount = fetchOne("SELECT COUNT(*) as total FROM customers WHERE package_id = ?", [$packageId])['total'];
                if ($customerCount > 0) {
                    setFlash('error', "Tidak dapat menghapus paket yang masih memiliki {$customerCount} pelanggan");
                    redirect('packages.php');
                }
                
                if (delete('packages', 'id = ?', [$packageId])) {
                    setFlash('success', 'Paket berhasil dihapus');
                    logActivity('DELETE_PACKAGE', "ID: {$packageId}");
                } else {
                    setFlash('error', 'Gagal menghapus paket');
                }
                redirect('packages.php');
                break;
        }
    }
}

// Handle Export XLSX, Template XLSX, & CSV (Format Paket Layanan Webill)
$getAction = $_GET['action'] ?? '';
if ($getAction === 'export_xlsx' || $getAction === 'export_excel') {
    $rows = buildPackageExportRows();
    $binary = buildXlsxBinary('Paket Layanan', $packageHeaders, $rows, 'FF0E7490');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="paket_layanan_' . date('Y-m-d_H-i-s') . '.xlsx"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: max-age=0');
    header('Pragma: public');
    echo $binary;
    exit;
}

if ($getAction === 'download_template') {
    $sampleRows = [
        ['Paket 20 mbps', 'Upto 20 Mbps', '230000', 'Paket20Mbps', 'ISOLIR', '', 'Ya']
    ];
    $binary = buildXlsxBinary('Paket Layanan', $packageHeaders, $sampleRows, 'FF0E7490');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="template_paket_layanan.xlsx"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: max-age=0');
    header('Pragma: public');
    echo $binary;
    exit;
}

if ($getAction === 'export_csv') {
    $rows = buildPackageExportRows();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="export_paket_layanan.csv"');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, $packageHeaders);
    foreach ($rows as $r) {
        fputcsv($output, $r);
    }
    fclose($output);
    exit;
}

// Get data
$packages = fetchAll("
    SELECT p.*, COUNT(c.id) as customer_count 
    FROM packages p 
    LEFT JOIN customers c ON p.id = c.package_id 
    GROUP BY p.id 
    ORDER BY p.name
");

// Get MikroTik profiles from actual MikroTik
$mikrotikConnected = true;
$mikrotikProfiles = mikrotikGetProfiles();

// If connection fails, use fallback profiles
if (empty($mikrotikProfiles)) {
    $mikrotikConnected = false;
    $mikrotikProfiles = [
        ['name' => 'default'],
        ['name' => '10Mbps'],
        ['name' => '20Mbps'],
        ['name' => '50Mbps'],
        ['name' => 'isolir-10Mbps'],
        ['name' => 'isolir-20Mbps'],
        ['name' => 'isolir-50Mbps']
    ];
}

ob_start();
?>

<?php if (!$mikrotikConnected): ?>
<div style="background: rgba(255, 0, 0, 0.1); border: 1px solid #ff4444; border-radius: 8px; padding: 15px; margin-bottom: 20px;">
    <div style="display: flex; align-items: center; gap: 10px; color: #ff6666;">
        <i class="fas fa-exclamation-triangle" style="font-size: 1.2rem;"></i>
        <div>
            <strong>Gagal terhubung ke MikroTik!</strong>
            <p style="margin: 5px 0 0 0; font-size: 0.9rem; color: #ffaaaa;">
                Profile yang ditampilkan adalah profil default. 
                Silakan periksa pengaturan MikroTik di <a href="settings.php" style="color: #66ccff;">Settings</a> 
                untuk memastikan kredensial benar.
            </p>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns: repeat(4, 1fr); gap: 15px; margin-bottom: 30px;">
    <div class="stat-card">
        <div class="stat-icon cyan">
            <i class="fas fa-box"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo count($packages); ?></h3>
            <p>Total Paket</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon green">
            <i class="fas fa-users"></i>
        </div>
        <div class="stat-info">
            <?php 
            $totalCustomers = array_sum(array_column($packages, 'customer_count'));
            ?>
            <h3><?php echo $totalCustomers; ?></h3>
            <p>Pelanggan Aktif</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon purple">
            <i class="fas fa-star"></i>
        </div>
        <div class="stat-info">
            <?php 
            $mostPopularPackage = '-';
            $maxCustomers = 0;
            $avgPrice = 0;
            $totalPrice = 0;
            $countPrice = 0;
            
            foreach ($packages as $p) {
                if ($p['customer_count'] > $maxCustomers) {
                    $maxCustomers = $p['customer_count'];
                    $mostPopularPackage = $p['name'];
                }
                $totalPrice += $p['price'];
                $countPrice++;
            }
            
            if ($countPrice > 0) {
                $avgPrice = $totalPrice / $countPrice;
            }
            ?>
            <h3 style="font-size: 1.2rem;"><?php echo htmlspecialchars($mostPopularPackage); ?></h3>
            <p>Paket Terlaris</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon orange">
            <i class="fas fa-check-double"></i>
        </div>
        <div class="stat-info">
            <?php 
            $activePackages = 0;
            foreach ($packages as $p) {
                if ($p['customer_count'] > 0) {
                    $activePackages++;
                }
            }
            ?>
            <h3><?php echo $activePackages; ?></h3>
            <p>Paket Terpakai</p>
        </div>
    </div>
</div>

<style>
    @media (max-width: 768px) {
        .stats-grid {
            grid-template-columns: repeat(2, 1fr) !important;
        }
        .stat-card {
            padding: 15px;
        }
        .stat-icon {
            width: 40px;
            height: 40px;
            font-size: 1.2rem;
        }
        .stat-info h3 {
            font-size: 1.5rem;
        }
        .stat-info p {
            font-size: 0.8rem;
        }
    }
</style>

<!-- Add Package Form -->
<div class="card">
    <div class="card-header" style="display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between;">
        <h3 class="card-title"><i class="fas fa-plus-circle"></i> Tambah Paket Baru</h3>
        
        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <a href="?action=export_xlsx" class="btn btn-primary btn-sm" style="background: linear-gradient(135deg, #10b981, #059669);" title="Export Paket ke Excel (.xlsx) format Webill">
                <i class="fas fa-file-excel"></i> Export (.xlsx)
            </a>
            <a href="?action=export_csv" class="btn btn-secondary btn-sm">
                <i class="fas fa-file-csv"></i> Export CSV
            </a>
            <a href="?action=download_template" class="btn btn-secondary btn-sm" style="border-color: var(--neon-cyan); color: var(--neon-cyan);">
                <i class="fas fa-download"></i> Template (.xlsx)
            </a>
            <button type="button" onclick="openImportPackageModal()" class="btn btn-primary btn-sm">
                <i class="fas fa-file-import"></i> Import (.xlsx / .csv)
            </button>
        </div>
    </div>
    
    <form method="POST">
        <input type="hidden" name="action" value="add">
        <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
        
        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 20px;">
            <div class="form-group">
                <label class="form-label">Nama Paket</label>
                <input type="text" name="name" class="form-control" required placeholder="Misal: Paket 20 mbps">
            </div>

            <div class="form-group">
                <label class="form-label">Kecepatan</label>
                <input type="text" name="speed" class="form-control" placeholder="Misal: Upto 20 Mbps">
            </div>
            
            <div class="form-group">
                <label class="form-label">Harga per Bulan (Rp)</label>
                <input type="number" name="price" class="form-control" required placeholder="230000">
            </div>

            <div class="form-group" style="display: flex; align-items: center; padding-top: 26px;">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; font-weight: 600; color: var(--text-primary);">
                    <input type="checkbox" name="is_public" value="1" checked style="width: 18px; height: 18px;">
                    <span>Tampilkan ke Publik (Ya/Tidak)</span>
                </label>
            </div>
            
            <div class="form-group">
                <label class="form-label">Profile MikroTik (Normal)</label>
                <select name="profile_normal" id="profile_normal" class="form-control" required style="color: var(--text-primary); background: var(--bg-card);">
                    <?php foreach ($mikrotikProfiles as $profile): ?>
                        <option value="<?php echo htmlspecialchars($profile['name']); ?>">
                            <?php echo htmlspecialchars($profile['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div id="profile_info_normal" class="profile-info-display" style="margin-top: 8px; font-size: 0.85rem; padding: 8px; border-radius: 6px; background: rgba(0,255,255,0.05); border: 1px dashed rgba(0,255,255,0.2); display: none;"></div>
                <small style="color: var(--text-muted);">Profile saat pelanggan aktif</small>
            </div>
            
            <div class="form-group">
                <label class="form-label">Profile MikroTik (Isolir)</label>
                <select name="profile_isolir" id="profile_isolir" class="form-control" required style="color: var(--text-primary); background: var(--bg-card);">
                    <?php foreach ($mikrotikProfiles as $profile): ?>
                        <option value="<?php echo htmlspecialchars($profile['name']); ?>">
                            <?php echo htmlspecialchars($profile['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div id="profile_info_isolir" class="profile-info-display" style="margin-top: 8px; font-size: 0.85rem; padding: 8px; border-radius: 6px; background: rgba(255,150,0,0.05); border: 1px dashed rgba(255,150,0,0.2); display: none;"></div>
                <small style="color: var(--text-muted);">Profile saat pelanggan belum bayar</small>
            </div>
        </div>
        
        <div class="form-group">
            <label class="form-label">Keterangan</label>
            <textarea name="description" class="form-control" rows="2" placeholder="Keterangan tambahan (opsional)"></textarea>
        </div>
        
        <button type="submit" class="btn btn-primary">
            <i class="fas fa-save"></i> Simpan Paket
        </button>
    </form>
</div>

<!-- Packages Table -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><i class="fas fa-list"></i> Daftar Paket</h3>
    </div>
    
    <table class="data-table">
        <thead>
            <tr>
                <th>Nama Paket</th>
                <th>Harga</th>
                <th>Profile Normal</th>
                <th>Profile Isolir</th>
                <th>Pelanggan</th>
                <th>Aksi</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($packages)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 30px;">
                        Belum ada paket terdaftar
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($packages as $pkg): ?>
                <tr>
                    <td data-label="Nama Paket">
                        <strong><?php echo htmlspecialchars($pkg['name']); ?></strong>
                        <?php if (!empty($pkg['speed'])): ?>
                            <span class="badge badge-info" style="margin-left: 6px; font-size: 0.72rem;"><?php echo htmlspecialchars($pkg['speed']); ?></span>
                        <?php endif; ?>
                        <?php if (isset($pkg['is_public']) && (int)$pkg['is_public'] === 0): ?>
                            <span class="badge badge-secondary" style="margin-left: 4px; font-size: 0.72rem;">Privat</span>
                        <?php endif; ?>
                        <?php if ($pkg['description']): ?>
                            <br><small style="color: var(--text-muted);"><?php echo htmlspecialchars($pkg['description']); ?></small>
                        <?php endif; ?>
                    </td>
                    <td data-label="Harga">
                        <strong style="color: var(--neon-green);">
                            <?php echo formatCurrency($pkg['price']); ?>
                        </strong>
                    </td>
                    <td data-label="Profile Normal">
                        <span class="badge badge-success"><?php echo htmlspecialchars($pkg['profile_normal']); ?></span>
                    </td>
                    <td data-label="Profile Isolir">
                        <span class="badge badge-warning"><?php echo htmlspecialchars($pkg['profile_isolir']); ?></span>
                    </td>
                    <td data-label="Jumlah Pelanggan"><?php echo $pkg['customer_count']; ?> pelanggan</td>
                    <td data-label="Aksi">
                        <button class="btn btn-secondary btn-sm" onclick="editPackage(<?php echo $pkg['id']; ?>)">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button class="btn btn-secondary btn-sm" onclick="deletePackage(<?php echo $pkg['id']; ?>)">
                            <i class="fas fa-trash"></i>
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Import Package Modal -->
<div id="importPackageModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.8); z-index: 2050; overflow-y: auto; padding: 40px 0;">
    <div class="card" style="width: 520px; max-width: 92%; margin: 0 auto; position: relative;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-file-import"></i> Import Paket Layanan</h3>
            <button type="button" onclick="closeImportPackageModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.25rem;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <p style="font-size: 0.88rem; color: var(--text-secondary); margin-bottom: 16px;">
            Upload file <code>.xlsx</code>, <code>.xls</code>, atau <code>.csv</code> sesuai template <strong>Paket Layanan</strong> (<em>Nama Paket, Kecepatan, Harga (Rp), Profile Normal, Profile Isolir, Deskripsi, Publik (Ya/Tidak)</em>).
        </p>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="import_packages">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            <div class="form-group">
                <label class="form-label">Pilih File (.xlsx / .xls / .csv)</label>
                <input type="file" name="file" class="form-control" accept=".xlsx,.xls,.csv" required>
            </div>
            <div class="form-group">
                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.88rem; color: var(--text-secondary);">
                    <input type="checkbox" name="update_existing" value="1" style="width: 16px; height: 16px;">
                    <span>Update data jika <strong>Nama Paket</strong> sudah ada</span>
                </label>
            </div>
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary" style="flex: 1;">
                    <i class="fas fa-upload"></i> Upload &amp; Import
                </button>
                <a href="?action=download_template" class="btn btn-secondary">
                    <i class="fas fa-download"></i> Template (.xlsx)
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Edit Package Modal -->
<div id="editModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.8); z-index: 2000; overflow-y: auto; padding: 40px 0;">
    <div class="card" style="width: 500px; max-width: 90%; margin: 0 auto; position: relative;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-edit"></i> Edit Paket</h3>
            <button onclick="closeEditModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.25rem;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form id="editForm" method="POST">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            <input type="hidden" name="package_id" id="edit_package_id">
            
            <div class="form-group">
                <label class="form-label">Nama Paket</label>
                <input type="text" name="name" id="edit_name" class="form-control" required>
            </div>

            <div class="form-group">
                <label class="form-label">Kecepatan</label>
                <input type="text" name="speed" id="edit_speed" class="form-control" placeholder="Misal: Upto 20 Mbps">
            </div>
            
            <div class="form-group">
                <label class="form-label">Harga per Bulan</label>
                <input type="number" name="price" id="edit_price" class="form-control" required>
            </div>

            <div class="form-group">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; font-weight: 600; color: var(--text-primary);">
                    <input type="checkbox" name="is_public" id="edit_is_public" value="1" style="width: 18px; height: 18px;">
                    <span>Publik (Tampilkan di Paket Publik)</span>
                </label>
            </div>
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div class="form-group">
                    <label class="form-label">Profile Normal</label>
                    <select name="profile_normal" id="edit_profile_normal" class="form-control" required style="color: var(--text-primary); background: var(--bg-card);">
                        <?php foreach ($mikrotikProfiles as $profile): ?>
                            <option value="<?php echo htmlspecialchars($profile['name']); ?>">
                                <?php echo htmlspecialchars($profile['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="edit_profile_info_normal" class="profile-info-display" style="margin-top: 8px; font-size: 0.85rem; padding: 8px; border-radius: 6px; background: rgba(0,255,255,0.05); border: 1px dashed rgba(0,255,255,0.2); display: none;"></div>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Profile Isolir</label>
                    <select name="profile_isolir" id="edit_profile_isolir" class="form-control" required style="color: var(--text-primary); background: var(--bg-card);">
                        <?php foreach ($mikrotikProfiles as $profile): ?>
                            <option value="<?php echo htmlspecialchars($profile['name']); ?>">
                                <?php echo htmlspecialchars($profile['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="edit_profile_info_isolir" class="profile-info-display" style="margin-top: 8px; font-size: 0.85rem; padding: 8px; border-radius: 6px; background: rgba(255,150,0,0.05); border: 1px dashed rgba(255,150,0,0.2); display: none;"></div>
                </div>
            </div>
            
            <div class="form-group">
                <label class="form-label">Keterangan</label>
                <textarea name="description" id="edit_description" class="form-control" rows="2"></textarea>
            </div>
            
            <div style="display: flex; gap: 10px; justify-content: flex-end; margin-top: 10px;">
                <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Batal</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Simpan</button>
            </div>
        </form>
    </div>
</div>

<script>
const packagesData = <?php echo json_encode($packages); ?>;
const mikrotikProfiles = <?php echo json_encode($mikrotikProfiles); ?>;

function updateProfileInfo(selectId, displayId) {
    const select = document.getElementById(selectId);
    const display = document.getElementById(displayId);
    const profileName = select.value;
    
    if (!profileName || !mikrotikProfiles) {
        display.style.display = 'none';
        return;
    }
    
    // Find profile in our list
    const profile = mikrotikProfiles.find(p => p.name === profileName);
    
    if (profile) {
        let html = '<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 5px;">';
        
        // Key fields to display
        if (profile['rate-limit']) {
            html += `<div><strong><i class="fas fa-tachometer-alt"></i> Limit:</strong> ${profile['rate-limit']}</div>`;
        }
        if (profile['local-address']) {
            html += `<div><strong><i class="fas fa-server"></i> Local:</strong> ${profile['local-address']}</div>`;
        }
        if (profile['remote-address']) {
            html += `<div><strong><i class="fas fa-globe"></i> Remote Pool:</strong> ${profile['remote-address']}</div>`;
        }
        if (profile['session-timeout']) {
            html += `<div><strong><i class="fas fa-clock"></i> Timeout:</strong> ${profile['session-timeout']}</div>`;
        }
        if (profile['only-one']) {
            html += `<div><strong><i class="fas fa-user-lock"></i> Only One:</strong> ${profile['only-one']}</div>`;
        }
        
        html += '</div>';
        
        // If no key fields found, show "General profile info"
        if (html === '<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 5px;"></div>') {
            html = `<div><i class="fas fa-info-circle"></i> Profile: <strong>${profile.name}</strong></div>`;
        }
        
        display.innerHTML = html;
        display.style.display = 'block';
    } else {
        display.style.display = 'none';
    }
}

// Initial update for Add form
document.addEventListener('DOMContentLoaded', function() {
    updateProfileInfo('profile_normal', 'profile_info_normal');
    updateProfileInfo('profile_isolir', 'profile_info_isolir');
});

// Event listeners for Add form
document.getElementById('profile_normal').addEventListener('change', () => updateProfileInfo('profile_normal', 'profile_info_normal'));
document.getElementById('profile_isolir').addEventListener('change', () => updateProfileInfo('profile_isolir', 'profile_info_isolir'));

// Event listeners for Edit modal
document.getElementById('edit_profile_normal').addEventListener('change', () => updateProfileInfo('edit_profile_normal', 'edit_profile_info_normal'));
document.getElementById('edit_profile_isolir').addEventListener('change', () => updateProfileInfo('edit_profile_isolir', 'edit_profile_info_isolir'));

function editPackage(id) {
    const pkg = packagesData.find(p => p.id == id);
    if (!pkg) {
        alert('Paket tidak ditemukan!');
        return;
    }
    
    document.getElementById('edit_package_id').value = pkg.id;
    document.getElementById('edit_name').value = pkg.name || '';
    document.getElementById('edit_speed').value = pkg.speed || '';
    document.getElementById('edit_price').value = pkg.price || '';
    document.getElementById('edit_is_public').checked = (!('is_public' in pkg) || pkg.is_public === null || parseInt(pkg.is_public, 10) === 1);

    const ensureOption = (selId, val) => {
        const sel = document.getElementById(selId);
        if (!sel || !val) return;
        if (!Array.from(sel.options).some(o => o.value === val)) {
            const opt = document.createElement('option');
            opt.value = val;
            opt.textContent = val;
            sel.appendChild(opt);
        }
        sel.value = val;
    };
    ensureOption('edit_profile_normal', pkg.profile_normal || '');
    ensureOption('edit_profile_isolir', pkg.profile_isolir || '');
    document.getElementById('edit_description').value = pkg.description || '';
    
    // Update profile info in modal
    updateProfileInfo('edit_profile_normal', 'edit_profile_info_normal');
    updateProfileInfo('edit_profile_isolir', 'edit_profile_info_isolir');
    
    document.getElementById('editForm').action = 'packages.php';
    document.getElementById('editModal').style.display = 'flex';
}

function deletePackage(id) {
    const pkg = packagesData.find(p => p.id == id);
    if (!pkg) return;
    
    if (confirm('Yakin ingin menghapus paket "' + pkg.name + '"?\n\nPelanggan yang menggunakan paket ini akan terpengaruh!')) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML = `
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            <input type="hidden" name="package_id" value="${id}">
        `;
        document.body.appendChild(form);
        form.submit();
    }
}

function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
}

function openImportPackageModal() {
    document.getElementById('importPackageModal').style.display = 'flex';
}

function closeImportPackageModal() {
    document.getElementById('importPackageModal').style.display = 'none';
}

document.getElementById('importPackageModal').addEventListener('click', function(e) {
    if (e.target === this) {
        closeImportPackageModal();
    }
});

document.getElementById('editModal').addEventListener('click', function(e) {
    if (e.target === this) {
        closeEditModal();
    }
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeEditModal();
        closeImportPackageModal();
    }
});
</script>

<?php
$content = ob_get_clean();
require_once '../includes/layout.php';
