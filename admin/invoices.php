<?php
/**
 * Invoices Management
 */

require_once '../includes/auth.php';
requireAdminLogin();

$pageTitle = 'Invoice';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || !verifyCsrfToken($_POST['csrf_token'])) {
        setFlash('error', 'Invalid CSRF token');
        redirect('invoices.php');
    }

    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'generate':
                // Generate invoices for both active and isolated customers
                $customers = fetchAll("SELECT * FROM customers WHERE status IN ('active', 'isolated')");
                $generatedCount = 0;
                $currentMonth = date('Y-m');
                
                foreach ($customers as $customer) {
                    // Check if invoice already exists for this month
                    $existingInvoice = fetchOne("
                        SELECT id FROM invoices 
                        WHERE customer_id = ? 
                        AND DATE_FORMAT(created_at, '%Y-%m') = ?",
                        [$customer['id'], $currentMonth]
                    );
                    
                    if (!$existingInvoice) {
                        $package = fetchOne("SELECT * FROM packages WHERE id = ?", [$customer['package_id']]);
                        
                        if ($package) {
                            $dueDate = getCustomerDueDate($customer, $currentMonth . '-01');
                            $invoiceData = [
                                'invoice_number' => generateInvoiceNumber(),
                                'customer_id' => $customer['id'],
                                'amount' => $package['price'],
                                'status' => 'unpaid',
                                'due_date' => $dueDate,
                                'created_at' => date('Y-m-d H:i:s')
                            ];
                            
                            insert('invoices', $invoiceData);
                            $generatedCount++;
                            
                            // Dispatch via WhatsApp Gateway
                            if (!empty($customer['phone'])) {
                                require_once __DIR__ . '/../includes/whatsapp.php';
                                $message = buildWhatsAppMessage('invoice_created', getUniversalWaVariables($customer, $invoiceData));
                                if (!empty($message)) sendWhatsAppMessage($customer['phone'], $message);
                            }
                        }
                    }
                }
                
                setFlash('success', "Invoice berhasil digenerate untuk {$generatedCount} pelanggan aktif");
                logActivity('GENERATE_INVOICES', "Generated {$generatedCount} invoices for " . date('F Y'));
                redirect('invoices.php');
                break;
                
            case 'pay':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice) {
                    // Update invoice status
                    update('invoices', [
                        'status' => 'paid',
                        'paid_at' => date('Y-m-d H:i:s'),
                        'payment_method' => sanitize($_POST['payment_method'] ?? 'Manual'),
                        'updated_at' => date('Y-m-d H:i:s')
                    ], 'id = ?', [$invoiceId]);
                    
                    // Retrieve customer BEFORE unisolate code below runs so we know their prior state!
                    $customer = fetchOne("SELECT * FROM customers WHERE id = ?", [$invoice['customer_id']]);
                    $wasIsolated = ($customer && $customer['status'] === 'isolated');
                    
                    // Unisolate customer
                    if ($wasIsolated) {
                        unisolateCustomer($invoice['customer_id']);
                    }
                    
                    // Broadcast WhatsApp Payment Success
                    if ($customer && !empty($customer['phone'])) {
                        require_once __DIR__ . '/../includes/whatsapp.php';
                        $templateKey = $wasIsolated ? 'payment_success_isolated' : 'payment_success_normal';
                        $message = buildWhatsAppMessage($templateKey, getUniversalWaVariables($customer, $invoice));
                        if (!empty($message)) sendWhatsAppMessage($customer['phone'], $message);
                    }
                    
                    setFlash('success', 'Invoice berhasil dibayar');
                    logActivity('PAY_INVOICE', "Invoice: {$invoice['invoice_number']}");
                } else {
                    setFlash('error', 'Invoice tidak ditemukan');
                }
                redirect('invoices.php');
                break;

            case 'approve_manual':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice && $invoice['status'] === 'pending') {
                    update('invoices', [
                        'status' => 'paid',
                        'paid_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s')
                    ], 'id = ?', [$invoiceId]);
                    
                    $customer = fetchOne("SELECT * FROM customers WHERE id = ?", [$invoice['customer_id']]);
                    $wasIsolated = ($customer && $customer['status'] === 'isolated');
                    
                    if ($wasIsolated) unisolateCustomer($invoice['customer_id']);
                    
                    if ($customer && !empty($customer['phone'])) {
                        require_once __DIR__ . '/../includes/whatsapp.php';
                        $templateKey = $wasIsolated ? 'payment_success_isolated' : 'payment_success_normal';
                        $message = buildWhatsAppMessage($templateKey, getUniversalWaVariables($customer, $invoice));
                        if (!empty($message)) sendWhatsAppMessage($customer['phone'], $message);
                    }
                    
                    setFlash('success', 'Bukti transfer disetujui, invoice lunas, dan layanan diaktifkan.');
                    logActivity('APPROVE_MANUAL', "Approved manual payment for Invoice: {$invoice['invoice_number']}");
                } else {
                    setFlash('error', 'Invoice tidak valid atau bukan status pending.');
                }
                redirect('invoices.php');
                break;

            case 'reject_manual':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice && $invoice['status'] === 'pending') {
                    update('invoices', [
                        'status' => 'unpaid',
                        'payment_proof' => NULL,
                        'updated_at' => date('Y-m-d H:i:s')
                    ], 'id = ?', [$invoiceId]);
                    
                    setFlash('success', 'Bukti transfer ditolak. Pelanggan diminta upload ulang.');
                    logActivity('REJECT_MANUAL', "Rejected manual payment for Invoice: {$invoice['invoice_number']}");
                } else {
                    setFlash('error', 'Invoice tidak valid.');
                }
                redirect('invoices.php');
                break;
                
            case 'unisolate_only':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice && $invoice['status'] === 'unpaid') {
                    if (unisolateCustomer($invoice['customer_id'])) {
                        setFlash('success', 'Pelanggan berhasil di-unisolate (tagihan tetap belum lunas)');
                    } else {
                        setFlash('error', 'Gagal meng-unisolate pelanggan');
                    }
                } else {
                    setFlash('error', 'Invoice tidak ditemukan atau sudah lunas');
                }
                redirect('invoices.php');
                break;
            
            case 'defer_next_month':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice && $invoice['status'] === 'unpaid') {
                    $customer = fetchOne("SELECT * FROM customers WHERE id = ?", [$invoice['customer_id']]);
                    
                    if ($customer) {
                        $nextMonthBase = date('Y-m-01', strtotime('+1 month'));
                        $newDueDate = getCustomerDueDate($customer, $nextMonthBase);
                        
                        $description = $invoice['description'] ?? '';
                        $note = 'Ditunda ke bulan berikutnya dari due date ' . $invoice['due_date'];
                        if ($description) {
                            $description .= ' | ' . $note;
                        } else {
                            $description = $note;
                        }
                        
                        update('invoices', [
                            'due_date' => $newDueDate,
                            'updated_at' => date('Y-m-d H:i:s')
                        ], 'id = ?', [$invoiceId]);
                        
                        if (isCustomerIsolated($invoice['customer_id'])) {
                            unisolateCustomer($invoice['customer_id']);
                        }
                        
                        setFlash('success', 'Invoice ditunda ke bulan berikutnya dan isolir pelanggan dibuka (jika sebelumnya terisolir).');
                        logActivity('DEFER_INVOICE', "Invoice: {$invoice['invoice_number']} deferred to {$newDueDate}");
                    } else {
                        setFlash('error', 'Pelanggan tidak ditemukan untuk invoice ini');
                    }
                } else {
                    setFlash('error', 'Invoice tidak ditemukan atau sudah lunas');
                }
                redirect('invoices.php');
                break;
                
            case 'edit':
                $invoiceId = (int)$_POST['invoice_id'];
                $amount = (float)$_POST['amount'];
                $dueDate = sanitize($_POST['due_date']);
                $status = sanitize($_POST['status']);
                
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice) {
                    $updateData = [
                        'amount' => $amount,
                        'due_date' => $dueDate,
                        'status' => $status,
                        'updated_at' => date('Y-m-d H:i:s')
                    ];
                    
                    // If status changed to paid, set paid_at
                    if ($status === 'paid' && $invoice['status'] !== 'paid') {
                        $updateData['paid_at'] = date('Y-m-d H:i:s');
                        $updateData['payment_method'] = 'Manual';
                        
                        $customer = fetchOne("SELECT * FROM customers WHERE id = ?", [$invoice['customer_id']]);
                        $wasIsolated = ($customer && $customer['status'] === 'isolated');
                        
                        // Unisolate customer if was isolated
                        if ($wasIsolated) {
                            unisolateCustomer($invoice['customer_id']);
                        }
                        
                        // Broadcast WhatsApp Payment Success
                        if ($customer && !empty($customer['phone'])) {
                            require_once __DIR__ . '/../includes/whatsapp.php';
                            $templateKey = $wasIsolated ? 'payment_success_isolated' : 'payment_success_normal';
                            $message = buildWhatsAppMessage($templateKey, getUniversalWaVariables($customer, $invoice));
                            if (!empty($message)) sendWhatsAppMessage($customer['phone'], $message);
                        }
                    }
                    
                    update('invoices', $updateData, 'id = ?', [$invoiceId]);
                    setFlash('success', 'Invoice berhasil diperbarui');
                    logActivity('EDIT_INVOICE', "Invoice: {$invoice['invoice_number']}");
                } else {
                    setFlash('error', 'Invoice tidak ditemukan');
                }
                redirect('invoices.php');
                break;
                
            case 'delete':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
                
                if ($invoice) {
                    if ($invoice['status'] === 'paid') {
                        setFlash('error', 'Invoice yang sudah lunas tidak dapat dihapus');
                    } else {
                        delete('invoices', 'id = ?', [$invoiceId]);
                        setFlash('success', 'Invoice berhasil dihapus');
                        logActivity('DELETE_INVOICE', "Invoice: {$invoice['invoice_number']}");
                    }
                } else {
                    setFlash('error', 'Invoice tidak ditemukan');
                }
                redirect('invoices.php');
                break;
                
            case 'delete_all':
                if ($_POST['confirm_text'] !== 'HAPUS SEMUA') {
                    setFlash('error', 'Konfirmasi gagal. Ketik "HAPUS SEMUA" untuk menghapus semua invoice.');
                } else {
                    $pdo = getDB();
                    // Delete all invoices
                    $pdo->exec("DELETE FROM invoices");
                    // Reset auto increment so IDs climb from 1 again
                    $pdo->exec("ALTER TABLE invoices AUTO_INCREMENT = 1");
                    
                    setFlash('success', 'Seluruh data invoice berhasil dihapus secara permanen.');
                    logActivity('DELETE_ALL_INVOICES', 'Admin executed a total master clear of the invoices table.');
                }
                redirect('invoices.php');
                break;
                
            case 'create_manual':
                // Create manual invoice for specific customer
                $customerId = (int)$_POST['customer_id'];
                $amount = (float)$_POST['manual_amount'];
                $dueDate = sanitize($_POST['manual_due_date']);
                $description = sanitize($_POST['manual_description'] ?? '');
                
                $customer = fetchOne("SELECT * FROM customers WHERE id = ?", [$customerId]);
                
                if ($customer) {
                    $invoiceData = [
                        'invoice_number' => generateInvoiceNumber(),
                        'customer_id' => $customerId,
                        'amount' => $amount,
                        'status' => 'unpaid',
                        'due_date' => $dueDate,
                        'created_at' => date('Y-m-d H:i:s')
                    ];
                    
                    insert('invoices', $invoiceData);
                    
                    // Dispatch via WhatsApp Gateway
                    if (!empty($customer['phone'])) {
                        require_once __DIR__ . '/../includes/whatsapp.php';
                        $message = buildWhatsAppMessage('invoice_created', getUniversalWaVariables($customer, $invoiceData));
                        if (!empty($message)) sendWhatsAppMessage($customer['phone'], $message);
                    }
                    
                    setFlash('success', 'Invoice manual berhasil dibuat dan WA terkirim');
                    logActivity('CREATE_INVOICE', "Manual invoice for customer: {$customer['name']}");
                } else {
                    setFlash('error', 'Pelanggan tidak ditemukan');
                }
                redirect('invoices.php');
                break;
                
            case 'send_wa':
                $invoiceId = (int)$_POST['invoice_id'];
                $invoice = fetchOne("
                    SELECT i.*, c.name, c.phone 
                    FROM invoices i 
                    JOIN customers c ON i.customer_id = c.id 
                    WHERE i.id = ?
                ", [$invoiceId]);
                
                if ($invoice && !empty($invoice['phone'])) {
                    require_once __DIR__ . '/../includes/whatsapp.php';
                    // We map $invoice to BOTH $customer and $invoice arguments to allow lookup since it's a JOIN query
                    $message = buildWhatsAppMessage('invoice_reminder_1', getUniversalWaVariables($invoice, $invoice));
                    
                    $res = sendWhatsAppMessage($invoice['phone'], $message);
                    if (isset($res['success']) && $res['success']) {
                        setFlash('success', 'WhatsApp Reminder berhasil dikirim via Gateway API!');
                    } else {
                        setFlash('error', 'Gagal kirim WA: ' . ($res['message'] ?? 'Unknown Gateway Error'));
                    }
                } else {
                    setFlash('error', 'Invoice atau Nomor HP pelanggan tidak valid.');
                }
                redirect('invoices.php');
                break;
        }
    }
}

// Get data
$invoices = fetchAll("
    SELECT i.*, c.name as customer_name, c.pppoe_username, c.phone 
    FROM invoices i 
    LEFT JOIN customers c ON i.customer_id = c.id 
    ORDER BY i.created_at DESC
");

// Get active customers for manual invoice
$customers = fetchAll("SELECT id, name, pppoe_username, package_id FROM customers WHERE status = 'active' ORDER BY name");

$totalInvoices = count($invoices);
$paidInvoices = count(array_filter($invoices, fn($i) => $i['status'] === 'paid'));
$unpaidInvoices = $totalInvoices - $paidInvoices;
$currentMonthKey = date('Y-m');
$paidThisMonth = array_filter($invoices, fn($i) => $i['status'] === 'paid' && !empty($i['paid_at']) && date('Y-m', strtotime($i['paid_at'])) === $currentMonthKey);
$monthRevenue = array_sum(array_column($paidThisMonth, 'amount'));

ob_start();
?>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns: repeat(4, 1fr); margin-bottom: 30px;">
    <div class="stat-card">
        <div class="stat-icon purple">
            <i class="fas fa-file-invoice-dollar"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $totalInvoices; ?></h3>
            <p>Total Invoice</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon green">
            <i class="fas fa-check"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $paidInvoices; ?></h3>
            <p>Lunas (Paid)</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon red">
            <i class="fas fa-clock"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo $unpaidInvoices; ?></h3>
            <p>Belum Bayar</p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon cyan">
            <i class="fas fa-money-bill"></i>
        </div>
        <div class="stat-info">
            <h3><?php echo formatCurrency($monthRevenue); ?></h3>
            <p>Total Pendapatan Bulan Ini</p>
        </div>
    </div>
</div>

<!-- Generate Invoice & Manual Invoice -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><i class="fas fa-magic"></i> Generate Invoice</h3>
        <span style="color: var(--text-muted); font-size: 0.85rem;">
            <?php 
            $currentMonth = date('F Y');
            $existingThisMonth = fetchOne("SELECT COUNT(*) as count FROM invoices WHERE DATE_FORMAT(created_at, '%Y-%m') = ?", [date('Y-m')]);
            echo "Bulan ini: {$existingThisMonth['count']} invoice";
            ?>
        </span>
    </div>
    
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
        <!-- Auto Generate -->
        <div>
            <p style="margin-bottom: 10px; color: var(--text-secondary);">Generate otomatis untuk semua pelanggan aktif bulan ini:</p>
            <form method="POST" onsubmit="return confirm('Generate invoice untuk semua pelanggan aktif bulan ini?');">
                <input type="hidden" name="action" value="generate">
                <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-magic"></i> Generate Invoice Bulan Ini
                </button>
            </form>
        </div>
        
        <!-- Manual Invoice -->
        <div>
            <p style="margin-bottom: 10px; color: var(--text-secondary);">Buat invoice manual untuk pelanggan tertentu:</p>
            <button type="button" class="btn btn-secondary" onclick="openManualInvoiceModal()">
                <i class="fas fa-plus"></i> Buat Invoice Manual
            </button>
        </div>
    </div>
</div>

<!-- Invoices Table -->
<div class="card">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
        <h3 class="card-title" style="margin: 0;"><i class="fas fa-history"></i> Riwayat Tagihan</h3>
        <div style="display: flex; gap: 10px; align-items: center;">
            <input type="text" id="searchInvoice" class="form-control" placeholder="Cari invoice..." style="width: 250px;">
            <button class="btn btn-danger" onclick="openDeleteAllModal()" title="Hapus Semua Invoice" style="white-space: nowrap;">
                <i class="fas fa-trash-alt"></i> Hapus Semua
            </button>
        </div>
    </div>
    
    <table class="data-table" id="invoiceTable">
        <thead>
            <tr>
                <th>#Invoice</th>
                <th>Pelanggan</th>
                <th>Periode</th>
                <th>Jumlah</th>
                <th>Status</th>
                <th>Jatuh Tempo</th>
                <th>Aksi</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($invoices)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 30px;" data-label="Data">
                        Belum ada data invoice
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($invoices as $inv): ?>
                <tr>
                    <td data-label="#Invoice">
                        <code style="color: var(--neon-cyan);">
                            <?php echo htmlspecialchars($inv['invoice_number']); ?>
                        </code>
                    </td>
                    <td data-label="Pelanggan">
                        <strong><?php echo htmlspecialchars($inv['customer_name']); ?></strong><br>
                        <small style="color: var(--text-muted);"><?php echo htmlspecialchars($inv['pppoe_username']); ?></small>
                    </td>
                    <td data-label="Periode"><?php echo date('F Y', strtotime($inv['created_at'])); ?></td>
                    <td data-label="Jumlah">
                        <strong style="color: var(--neon-green);">
                            <?php echo formatCurrency($inv['amount']); ?>
                        </strong>
                    </td>
                    <td data-label="Status">
                        <?php if ($inv['status'] === 'paid'): ?>
                            <span class="badge badge-success">Lunas</span>
                            <?php if ($inv['paid_at']): ?>
                                <br><small style="color: var(--text-muted);"><?php echo date('d/m/Y H:i', strtotime($inv['paid_at'])); ?></small>
                            <?php endif; ?>
                        <?php elseif ($inv['status'] === 'cancelled'): ?>
                            <span class="badge badge-secondary">Batal</span>
                        <?php elseif ($inv['status'] === 'pending'): ?>
                            <span class="badge badge-warning" style="background: rgba(255,165,0,0.2); color: #ffa500; border: 1px solid #ffa500;">Pending Approval (<?php echo strtoupper(htmlspecialchars($inv['payment_method'] ?: 'Manual')); ?>)</span><br>
                            <?php if ($inv['payment_proof']): ?>
                                <button type="button" class="btn btn-secondary btn-sm" style="margin-top: 5px; padding: 2px 8px; font-size: 0.75rem;" 
                                    onclick="viewProof('<?php echo '../uploads/' . $inv['payment_proof']; ?>')">
                                    <i class="fas fa-image"></i> Lihat Bukti
                                </button>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="badge badge-warning">Belum Bayar</span>
                            <?php if (strtotime($inv['due_date']) < time()): ?>
                                <span class="badge badge-danger" style="margin-left: 5px;">Telat</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td data-label="Jatuh Tempo"><?php echo formatDate($inv['due_date']); ?></td>
                    <td data-label="Aksi">
                        <div style="display: flex; gap: 5px; flex-wrap: wrap;">
                            <?php if ($inv['status'] === 'unpaid'): ?>
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Tandai tagihan ini sebagai Lunas?');">
                                    <input type="hidden" name="action" value="pay">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                    <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                    <input type="hidden" name="payment_method" value="Manual">
                                    <button type="submit" class="btn btn-primary btn-sm" title="Bayar Lunas">
                                        <i class="fas fa-check"></i>
                                    </button>
                                </form>
                                
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Yakin ingin membuka isolir pelanggan ini tanpa melunasi tagihannya?');">
                                    <input type="hidden" name="action" value="unisolate_only">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                    <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm" title="Buka Isolir" style="background: var(--neon-purple); border-color: var(--neon-purple);">
                                        <i class="fas fa-unlock"></i>
                                    </button>
                                </form>
                                
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Tunda jatuh tempo invoice ini ke bulan berikutnya dan buka isolir pelanggan (jika terisolir)?');">
                                    <input type="hidden" name="action" value="defer_next_month">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                    <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm" title="Tunda ke Bulan Depan" style="background: var(--neon-cyan); border-color: var(--neon-cyan);">
                                        <i class="fas fa-calendar-plus"></i>
                                    </button>
                                </form>
                            <?php elseif ($inv['status'] === 'pending'): ?>
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Setujui pembayaran ini dan buka isolir pelanggan?');">
                                    <input type="hidden" name="action" value="approve_manual">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                    <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                    <button type="submit" class="btn btn-primary btn-sm" title="Approve Pembayaran" style="background: #10b981; border-color: #10b981;">
                                        <i class="fas fa-check-circle"></i> Approve
                                    </button>
                                </form>
                                
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Tolak bukti transfer ini? Pelanggan akan diminta upload ulang.');">
                                    <input type="hidden" name="action" value="reject_manual">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                    <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                    <button type="submit" class="btn btn-danger btn-sm" title="Tolak Pembayaran" style="background: #ef4444; border-color: #ef4444;">
                                        <i class="fas fa-times-circle"></i> Tolak
                                    </button>
                                </form>
                            <?php endif; ?>
                            
                            <button class="btn btn-secondary btn-sm" onclick="editInvoice(<?php echo htmlspecialchars(json_encode($inv)); ?>)" title="Edit">
                                <i class="fas fa-edit"></i>
                            </button>
                            
                            <?php if ($inv['status'] !== 'paid' && $inv['status'] !== 'pending'): ?>
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Hapus invoice ini?');">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                    <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                    <button type="submit" class="btn btn-danger btn-sm" title="Hapus">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            <?php endif; ?>
                            
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Kirimkan WhatsApp Reminder untuk tagihan ini via Gateway API?');">
                                <input type="hidden" name="action" value="send_wa">
                                <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                                <input type="hidden" name="invoice_id" value="<?php echo $inv['id']; ?>">
                                <button type="submit" class="btn btn-secondary btn-sm" title="Kirim Reminder WA Via API Gateway" style="background: var(--neon-green); border-color: var(--neon-green); color: black;">
                                    <i class="fab fa-whatsapp"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Edit Invoice Modal -->
<div id="editModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.8); z-index: 2000; align-items: center; justify-content: center;">
    <div class="card" style="width: 400px; max-width: 90%; margin: 2rem;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-edit"></i> Edit Invoice</h3>
            <button onclick="closeEditModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.25rem;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <form method="POST">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            <input type="hidden" name="invoice_id" id="edit_invoice_id">
            
            <div class="form-group">
                <label class="form-label">Invoice Number</label>
                <input type="text" id="edit_invoice_number" class="form-control" readonly style="background: rgba(255,255,255,0.05);">
            </div>
            
            <div class="form-group">
                <label class="form-label">Jumlah (Rp)</label>
                <input type="number" name="amount" id="edit_amount" class="form-control" required>
            </div>
            
            <div class="form-group">
                <label class="form-label">Jatuh Tempo</label>
                <input type="date" name="due_date" id="edit_due_date" class="form-control" required>
            </div>
            
            <div class="form-group">
                <label class="form-label">Status</label>
                <select name="status" id="edit_status" class="form-control" required>
                    <option value="unpaid">Belum Bayar</option>
                    <option value="pending">Menunggu Verifikasi Manual</option>
                    <option value="paid">Lunas</option>
                    <option value="cancelled">Batal</option>
                </select>
            </div>
            
            <div style="display: flex; gap: 10px; margin-top: 15px;">
                <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Batal</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i> Simpan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Manual Invoice Modal -->
<div id="manualModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.8); z-index: 2000; align-items: center; justify-content: center;">
    <div class="card" style="width: 400px; max-width: 90%; margin: 2rem;">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-plus"></i> Invoice Manual</h3>
            <button onclick="closeManualModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.25rem;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <form method="POST">
            <input type="hidden" name="action" value="create_manual">
            <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
            
            <div class="form-group">
                <label class="form-label">Pelanggan</label>
                <select name="customer_id" class="form-control" required>
                    <option value="">Pilih Pelanggan</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?php echo $c['id']; ?>">
                            <?php echo htmlspecialchars($c['name']); ?> (<?php echo htmlspecialchars($c['pppoe_username']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group">
                <label class="form-label">Jumlah (Rp)</label>
                <input type="number" name="manual_amount" class="form-control" required placeholder="Contoh: 150000">
            </div>
            
            <div class="form-group">
                <label class="form-label">Jatuh Tempo</label>
                <input type="date" name="manual_due_date" class="form-control" required value="<?php echo date('Y-m-d', strtotime('+7 days')); ?>">
            </div>
            
            <div class="form-group">
                <label class="form-label">Keterangan (Opsional)</label>
                <input type="text" name="manual_description" class="form-control" placeholder="Contoh: Tagihan tambahan">
            </div>
            
            <div style="display: flex; gap: 10px; margin-top: 15px;">
                <button type="button" class="btn btn-secondary" onclick="closeManualModal()">Batal</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-plus"></i> Buat Invoice
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Delete All Modal -->
<div id="deleteAllModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.8); z-index: 2000; align-items: center; justify-content: center;">
    <div class="card" style="width: 400px; max-width: 90%; margin: 2rem; border-top: 4px solid #ff4757;">
        <div class="card-header">
            <h3 class="card-title" style="color: #ff4757;"><i class="fas fa-exclamation-triangle"></i> Peringatan Bahaya</h3>
            <button onclick="closeDeleteAllModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.25rem;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <div class="card-body">
            <p style="margin-bottom: 15px; color: var(--text-primary);">
                Anda yakin ingin menghapus <strong>SELURUH</strong> data invoice pelanggan? Tindakan ini <strong>TIDAK BISA DIBATALKAN</strong> dan semua riwayat pembayaran akan dikosongkan secara permanen.
            </p>
            <form method="POST">
                <input type="hidden" name="action" value="delete_all">
                <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                
                <div class="form-group">
                    <label class="form-label">Ketik <strong>HAPUS SEMUA</strong> untuk konfirmasi:</label>
                    <input type="text" name="confirm_text" class="form-control" required autocomplete="off" placeholder="HAPUS SEMUA">
                </div>
                
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="button" class="btn btn-secondary" onclick="closeDeleteAllModal()" style="flex: 1;">Batal</button>
                    <button type="submit" class="btn btn-danger" style="flex: 1;">
                        <i class="fas fa-trash-alt"></i> Eksekusi
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Search functionality
document.getElementById('searchInvoice').addEventListener('input', function(e) {
    const search = e.target.value.toLowerCase();
    const rows = document.querySelectorAll('#invoiceTable tbody tr');
    
    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        if (text.includes(search)) {
            row.style.setProperty('display', '', '');
        } else {
            row.style.setProperty('display', 'none', 'important');
        }
    });
});

// Edit modal functions
function editInvoice(invoice) {
    document.getElementById('edit_invoice_id').value = invoice.id;
    document.getElementById('edit_invoice_number').value = invoice.invoice_number;
    document.getElementById('edit_amount').value = invoice.amount;
    document.getElementById('edit_due_date').value = invoice.due_date;
    document.getElementById('edit_status').value = invoice.status;
    document.getElementById('editModal').style.display = 'flex';
}

function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
}

// Manual invoice modal
function openManualInvoiceModal() {
    document.getElementById('manualModal').style.display = 'flex';
}

function closeManualModal() {
    document.getElementById('manualModal').style.display = 'none';
}

// Delete All Modal
function openDeleteAllModal() {
    document.getElementById('deleteAllModal').style.display = 'flex';
}

function closeDeleteAllModal() {
    document.getElementById('deleteAllModal').style.display = 'none';
}

// Send WhatsApp
function sendWhatsApp(phone, invoiceNumber, amount) {
    if (!phone) {
        alert('Nomor HP pelanggan tidak tersedia');
        return;
    }
    
    // Clean phone number
    phone = phone.replace(/[^0-9]/g, '');
    if (phone.startsWith('0')) {
        phone = '62' + phone.substring(1);
    }
    
    const message = `Halo,\n\nBerikut adalah informasi tagihan internet Anda:\n\nInvoice: ${invoiceNumber}\nJumlah: ${amount}\n\nMohon lakukan pembayaran sebelum jatuh tempo.\n\nTerima kasih.`;
    
    window.open(`https://wa.me/${phone}?text=${encodeURIComponent(message)}`, '_blank');
}

// Close modals on outside click
document.getElementById('editModal').addEventListener('click', function(e) {
    if (e.target === this) closeEditModal();
});

document.getElementById('manualModal').addEventListener('click', function(e) {
    if (e.target === this) closeManualModal();
});

document.getElementById('deleteAllModal').addEventListener('click', function(e) {
    if (e.target === this) closeDeleteAllModal();
});

// Close on Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeEditModal();
        closeManualModal();
        closeDeleteAllModal();
    }
});

// Proof Modal functions
function viewProof(url) {
    const modal = document.createElement('div');
    modal.id = 'proofPreviewModal';
    modal.style = 'position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.9); z-index: 9999; display: flex; align-items: center; justify-content: center; flex-direction: column; padding: 20px;';
    
    const content = `
        <div style="position: relative; max-width: 90%; max-height: 80vh;">
            <img src="${url}" style="max-width: 100%; max-height: 80vh; border: 2px solid var(--neon-cyan); border-radius: 8px;" onerror="this.onerror=null; this.parentElement.innerHTML='<div style=\'color:white; padding:50px; text-align:center;\'><i class=\'fas fa-file-pdf fa-5x\'></i><br><br>File PDF tidak dapat dipratinjau.<br><a href=\'${url}\' target=\'_blank\' class=\'btn btn-primary\' style=\'margin-top:20px; text-decoration:none;\'>Download / Buka PDF</a></div>';">
            <button onclick="document.getElementById('proofPreviewModal').remove()" style="position: absolute; top: -40px; right: -40px; background: none; border: none; color: white; font-size: 2rem; cursor: pointer;">&times;</button>
        </div>
        <div style="margin-top: 20px;">
            <a href="${url}" target="_blank" class="btn btn-secondary"><i class="fas fa-external-link-alt"></i> Buka Original</a>
            <button class="btn btn-primary" onclick="document.getElementById('proofPreviewModal').remove()"><i class="fas fa-times"></i> Tutup</button>
        </div>
    `;
    
    modal.innerHTML = content;
    document.body.appendChild(modal);
    
    modal.onclick = function(e) {
        if (e.target === modal) modal.remove();
    };
}
</script>

<?php
$content = ob_get_clean();
require_once '../includes/layout.php';
