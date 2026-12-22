<?php
/**
 * Export & Template Pelanggan (Excel .xlsx / CSV - Format Webill)
 */

require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/mikrotik_api.php';
require_once '../includes/xlsx.php';
requireAdminLogin();

$pageTitle = 'Export & Import Pelanggan';

$webillHeaders = [
    'Nama',
    'Nomor Identitas / KTP',
    'No HP',
    'PPPoE Username',
    'Paket',
    'Status',
    'Tgl Isolir',
    'Alamat',
    'Titik Maps',
    'ONU SN',
    'Password',
    'Status Tagihan'
];

function buildCustomerExportRows() {
    $customers = fetchAll("
        SELECT 
            c.id,
            c.name,
            c.identity_number,
            c.phone,
            c.pppoe_username,
            c.pppoe_password,
            c.router_id,
            c.package_id,
            p.name AS package_name,
            c.status,
            c.isolation_date,
            c.address,
            c.lat,
            c.lng,
            c.onu_sn,
            (
                SELECT i.status
                FROM invoices i
                WHERE i.customer_id = c.id
                ORDER BY i.created_at DESC, i.id DESC
                LIMIT 1
            ) AS latest_invoice_status
        FROM customers c
        LEFT JOIN packages p ON c.package_id = p.id
        ORDER BY c.created_at DESC, c.id DESC
    ");

    $rows = [];
    if (!is_array($customers)) {
        return $rows;
    }

    // Ambil secret password live dari MikroTik agar password export selalu sesuai secret asli
    $secretsMap = ['__any' => []];
    try {
        $secretsMap = mikrotikGetPppoeSecretsMap();
    } catch (Throwable $e) {}

    foreach ($customers as $c) {
        $lat = isset($c['lat']) && $c['lat'] !== '' ? (string)$c['lat'] : '';
        $lng = isset($c['lng']) && $c['lng'] !== '' ? (string)$c['lng'] : '';
        $titikMaps = '';
        if ($lat !== '' && $lng !== '' && ((float)$lat != 0 || (float)$lng != 0)) {
            $titikMaps = number_format((float)$lat, 8, '.', '') . ', ' . number_format((float)$lng, 8, '.', '');
        }

        $phone = !empty($c['phone']) ? normalizePhoneLocal($c['phone']) : '';
        $statusLabel = ($c['status'] ?? 'active') === 'active' ? 'Aktif' : 'Isolir';
        $billingStatus = (($c['latest_invoice_status'] ?? '') === 'paid') ? 'paid' : 'unpaid';

        $uname = trim((string)($c['pppoe_username'] ?? ''));
        $rId = (int)($c['router_id'] ?? 0);
        $mtPass = null;
        if ($uname !== '') {
            if (isset($secretsMap[$rId][$uname]) && $secretsMap[$rId][$uname] !== '') {
                $mtPass = $secretsMap[$rId][$uname];
            } elseif (isset($secretsMap['__any'][$uname]) && $secretsMap['__any'][$uname] !== '') {
                $mtPass = $secretsMap['__any'][$uname];
            }
        }
        $exportPassword = ($mtPass !== null) ? $mtPass : (!empty($c['pppoe_password']) ? $c['pppoe_password'] : '12345678');

        $rows[] = [
            (string)($c['name'] ?? ''),
            (string)($c['identity_number'] ?? ''),
            (string)$phone,
            (string)($c['pppoe_username'] ?? ''),
            (string)($c['package_name'] ?? ''),
            $statusLabel,
            (string)(!empty($c['isolation_date']) ? $c['isolation_date'] : 20),
            (string)($c['address'] ?? ''),
            $titikMaps,
            (string)($c['onu_sn'] ?? ''),
            (string)$exportPassword,
            $billingStatus
        ];
    }

    return $rows;
}

$action = $_GET['action'] ?? '';

// 1. Export Real XLSX (Webill Format)
if ($action === 'export_xlsx' || $action === 'export_excel') {
    $rows = buildCustomerExportRows();
    $binary = buildXlsxBinary('Template Pelanggan', $webillHeaders, $rows, 'FF0E7490');

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="customers_' . date('Y-m-d_H-i-s') . '.xlsx"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: max-age=0');
    header('Pragma: public');
    echo $binary;
    exit;
}

// 2. Download Blank/Sample Template XLSX (Persis Template Webill)
if ($action === 'download_template') {
    $samplePkg = fetchOne("SELECT name FROM packages ORDER BY price ASC LIMIT 1");
    $pkgSampleName = $samplePkg['name'] ?? 'Paket 20 mbps';

    $sampleRows = [
        [
            'Budi Santoso',
            '7302011204900001',
            '081234567890',
            'budi.net01',
            $pkgSampleName,
            'Aktif',
            '20',
            'Jl. Merdeka No. 10',
            '-5.29004800, 120.04869000',
            'ZTEGC1234567',
            '12345678',
            'paid'
        ],
        [
            'Siti Aminah',
            '7302015508920002',
            '085298765432',
            'siti.net02',
            $pkgSampleName,
            'Aktif',
            '20',
            'Jl. Sudirman No. 25',
            '-5.29112000, 120.04910000',
            '',
            '12345678',
            'unpaid'
        ]
    ];

    $binary = buildXlsxBinary('Template Pelanggan', $webillHeaders, $sampleRows, 'FF0E7490');

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="template_pelanggan_webill.xlsx"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: max-age=0');
    header('Pragma: public');
    echo $binary;
    exit;
}

// 3. Export CSV (Webill 12 Columns, UTF-8 BOM)
if ($action === 'export_csv') {
    $rows = buildCustomerExportRows();

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="customers_' . date('Y-m-d_H-i-s') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    // UTF-8 BOM agar Excel membaca karakter & leading zero rapi
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, $webillHeaders);

    foreach ($rows as $row) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
}

ob_start();
?>

<div style="max-width: 960px; margin: 0 auto; padding: 20px;">
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-download"></i> Export Pelanggan (Format Webill)</h3>
            <a href="customers.php" class="btn btn-secondary btn-sm">
                <i class="fas fa-arrow-left"></i> Kembali ke Pelanggan
            </a>
        </div>
        
        <p style="margin-bottom: 20px; color: var(--text-secondary);">
            Export data pelanggan dalam format Excel (<code>.xlsx</code>) atau CSV (12 kolom standar Webill: <em>Nama, Nomor Identitas / KTP, No HP, PPPoE Username, Paket, Status, Tgl Isolir, Alamat, Titik Maps, ONU SN, Password, Status Tagihan</em>) sehingga file hasil export bisa langsung di-import ke Webill maupun sebaliknya.
        </p>
        
        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <a href="?action=export_xlsx" class="btn btn-primary">
                <i class="fas fa-file-excel"></i> Download Excel (.xlsx)
            </a>
            <a href="?action=export_csv" class="btn btn-secondary">
                <i class="fas fa-file-csv"></i> Download CSV (.csv)
            </a>
            <a href="?action=download_template" class="btn btn-secondary" style="border-color: var(--neon-green); color: var(--neon-green);">
                <i class="fas fa-file-download"></i> Download Template Kosong (.xlsx)
            </a>
        </div>
    </div>
    
    <div class="card" style="margin-top: 20px;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-upload"></i> Import Pelanggan</h3>
        </div>
        
        <p style="margin-bottom: 20px; color: var(--text-secondary);">
            Upload file Excel (<code>.xlsx</code> / <code>.xls</code>) atau CSV hasil export Webill maupun Template Pelanggan.
        </p>
        
        <form method="POST" action="import.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            <div style="margin-bottom: 16px;">
                <label class="form-label">Pilih File (XLSX / XLS / CSV)</label>
                <input type="file" name="importFile" class="form-control" accept=".xlsx,.xls,.csv" required>
                <small style="color: var(--text-muted);">Mendukung format 12 kolom Webill dan format lama 9 kolom.</small>
            </div>

            <div style="margin-bottom: 20px;">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; color: var(--text-secondary);">
                    <input type="checkbox" name="update_existing" value="1" style="width: 16px; height: 16px;">
                    <span>Update data pelanggan jika <strong>PPPoE Username</strong> sudah ada di database</span>
                </label>
            </div>
            
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-upload"></i> Upload &amp; Import
                </button>
                <a href="?action=download_template" class="btn btn-secondary">
                    <i class="fas fa-download"></i> Download Template (.xlsx)
                </a>
            </div>
        </form>
    </div>
    
    <div class="card" style="margin-top: 20px;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-info-circle"></i> Struktur Kolom (Sheet: Template Pelanggan)</h3>
        </div>
        
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Kolom</th>
                        <th>Header</th>
                        <th>Deskripsi</th>
                        <th>Contoh</th>
                        <th>Wajib</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>A</td><td>Nama</td><td>Nama lengkap pelanggan</td><td>Budi Santoso</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>B</td><td>Nomor Identitas / KTP</td><td>NIK / Nomor identitas pelanggan</td><td>7302011204900001</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>C</td><td>No HP</td><td>Nomor WhatsApp (otomatis ke format 08xxx)</td><td>081234567890</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>D</td><td>PPPoE Username</td><td>Username PPPoE di MikroTik</td><td>budi.net01</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>E</td><td>Paket</td><td>Nama paket internet</td><td>Paket 20 mbps</td><td><span class="badge badge-success">Ya</span></td></tr>
                    <tr><td>F</td><td>Status</td><td>Aktif / Isolir</td><td>Aktif</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>G</td><td>Tgl Isolir</td><td>Tanggal isolir (1-28)</td><td>20</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>H</td><td>Alamat</td><td>Alamat pemasangan</td><td>Jl. Merdeka No. 10</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>I</td><td>Titik Maps</td><td>Koordinat gabungan (Latitude, Longitude)</td><td>-5.29004800, 120.04869000</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>J</td><td>ONU SN</td><td>Serial Number ONU / Modem</td><td>ZTEGC1234567</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>K</td><td>Password</td><td>Password PPPoE pelanggan</td><td>12345678</td><td><span class="badge badge-info">Opsional</span></td></tr>
                    <tr><td>L</td><td>Status Tagihan</td><td>Status tagihan bulan berjalan (<code>paid</code> / <code>unpaid</code>)</td><td>paid / unpaid</td><td><span class="badge badge-info">Opsional</span></td></tr>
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
    text-transform: uppercase;
}
</style>

<?php
$content = ob_get_clean();
require_once '../includes/layout.php';
