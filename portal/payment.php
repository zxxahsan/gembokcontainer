<?php
/**
 * Payment Page - Customer Portal
 */

require_once '../includes/auth.php';
require_once '../includes/qris.php';
requireCustomerLogin();

$pageTitle = 'Pembayaran';

// Get invoice ID
$invoiceId = (int)($_GET['invoice_id'] ?? 0);

if ($invoiceId === 0) {
    setFlash('error', 'Invoice tidak ditemukan');
    redirect('dashboard.php');
}

// Get invoice details with ownership check (IDOR Protection)
$customerSession = getCurrentCustomer();
$invoice = fetchOne("
    SELECT i.*, c.name as customer_name, c.phone as customer_phone, p.name as package_name 
    FROM invoices i 
    LEFT JOIN customers c ON i.customer_id = c.id 
    LEFT JOIN packages p ON c.package_id = p.id 
    WHERE i.id = ? AND i.customer_id = ?", 
    [$invoiceId, $customerSession['id']]
);

if (!$invoice) {
    setFlash('error', 'Invoice tidak ditemukan');
    redirect('dashboard.php');
}

// Gateway Settings
$gatewayEnabled = getSetting('ENABLE_TRIPAY_CUSTOMER', '1') === '1';
$qrisConfig = getQrisConfig();
$qrisEnabled = $qrisConfig['enable_customer'] && isQrisConfigured();
$manualEnabled = getSetting('ENABLE_MANUAL_CUSTOMER', '1') === '1';
$bankInfo = getSetting('MANUAL_PAYMENT_INFO', '');
$defaultGateway = 'tripay';
$qrisCalc = $qrisEnabled ? calculateCustomerQrisTotal($invoice['amount'], (int)$invoice['customer_id']) : ['base_amount' => (int)$invoice['amount'], 'fee' => 0, 'unique_discount' => 0, 'total_amount' => (int)$invoice['amount']];
$qrisTotalAmount = $qrisCalc['total_amount'];
$qrisUniqueDiscount = $qrisCalc['unique_discount'];
$qrisDynamicPayload = $qrisConfig['payload'] !== '' ? generateDynamicQris($qrisConfig['payload'], $qrisTotalAmount) : '';

require_once '../includes/payment.php';

// Get dynamic channels
$channelResult = getTripayChannels();
$paymentMethods = ($channelResult['success'] ?? false) ? $channelResult['data'] : [];
$channelError = !($channelResult['success'] ?? false) ? ($channelResult['message'] ?? 'Unable to fetch channels') : null;

$paymentLink = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCsrfToken($_POST['csrf_token'])) {
        setFlash('error', 'Sesi tidak valid atau telah kadaluarsa. Silakan coba lagi.');
        redirect('payment.php?invoice_id=' . $invoiceId);
    }
    
    $paymentType = $_POST['payment_type'] ?? '';
    
    if (($paymentType === 'manual' && $manualEnabled) || ($paymentType === 'qris' && $qrisEnabled)) {
        if (!isset($_FILES['payment_proof']) || $_FILES['payment_proof']['error'] !== UPLOAD_ERR_OK) {
            setFlash('error', 'Silakan upload bukti pembayaran yang valid.');
        } else {
            $file = $_FILES['payment_proof'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png', 'pdf'];
            
            if (!in_array($ext, $allowed)) {
                setFlash('error', 'Format file tidak diizinkan. Hanya JPG, PNG, atau PDF.');
            } else {
                $uploadDir = '../uploads/receipts/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                
                $prefix = $paymentType === 'qris' ? 'qris_' : 'inv_';
                $filename = $prefix . $invoiceId . '_' . time() . '.' . $ext;
                $uploadPath = $uploadDir . $filename;
                
                if (compressImage($file['tmp_name'], $uploadPath, 60)) {
                    update('invoices', [
                        'payment_method' => $paymentType === 'qris' ? 'qris' : 'manual',
                        'payment_proof' => 'receipts/' . $filename,
                        'status' => 'pending'
                    ], 'id = ?', [$invoiceId]);
                    
                    setFlash('success', 'Bukti pembayaran berhasil diupload. Silakan tunggu verifikasi admin.');
                    
                    // Notify Admin via WA
                    try {
                        require_once '../includes/whatsapp.php';
                        $adminWa = getSetting('WHATSAPP_ADMIN_NUMBER') ?: getSetting('WHATSAPP_ADMIN_PHONE');
                        if ($adminWa) {
                            $methodLabel = $paymentType === 'qris' ? 'QRIS' : 'Transfer Manual';
                            $msg = "🏦 *Konfirmasi Pembayaran {$methodLabel}*\n\n";
                            $msg .= "Pelanggan: {$invoice['customer_name']}\n";
                            $msg .= "Invoice: {$invoice['invoice_number']}\n";
                            if ($paymentType === 'qris') {
                                $msg .= "Tagihan Paket: " . formatCurrency($invoice['amount']) . "\n";
                                if ($qrisUniqueDiscount > 0) {
                                    $msg .= "Kode Unik QRIS: -" . formatCurrency($qrisUniqueDiscount) . "\n";
                                }
                                $msg .= "Nominal Bayar QRIS: " . formatCurrency($qrisTotalAmount) . "\n\n";
                            } else {
                                $msg .= "Nominal: " . formatCurrency($invoice['amount']) . "\n\n";
                            }
                            $msg .= "Bukti pembayaran telah diupload. Silakan cek dashboard admin untuk proses Approve.";
                            sendWhatsAppMessage($adminWa, $msg);
                        }
                    } catch (\Exception $e) {}
                    
                    redirect('dashboard.php');
                    exit;
                } else {
                    setFlash('error', 'Gagal menyimpan file bukti pembayaran.');
                }
            }
        }
    } elseif ($paymentType === 'gateway' && $gatewayEnabled) {
        $selectedPaymentMethod = $_POST['payment_method'] ?? '';
        
        if (empty($selectedPaymentMethod)) {
            setFlash('error', 'Silakan pilih metode pembayaran otomatis');
        } else {
            $billingMonthYear = date('F Y', strtotime($invoice['due_date']));
            $result = generatePaymentLink(
                $invoice['invoice_number'],
                $invoice['amount'],
                $invoice['customer_name'],
                $invoice['customer_phone'],
                $invoice['due_date'],
                $defaultGateway,
                $selectedPaymentMethod,
                "Tagihan Internet " . $billingMonthYear
            );
            
            if ($result['success']) {
                $paymentLink = $result['link'];
                update('invoices', ['payment_method' => $defaultGateway], 'id = ?', [$invoiceId]);
                
                // Direct redirect as requested by user
                header("Location: " . $paymentLink);
                exit;
            } else {
                setFlash('error', $result['message'] ?? 'Gagal generate payment link');
            }
        }
    }
}

ob_start();
?>

<div style="max-width: 800px; margin: 0 auto; padding: 20px;">
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-credit-card"></i> Detail Tagihan</h3>
        </div>
        
        <div style="margin-bottom: 30px;">
            <h4 style="color: var(--neon-cyan);">Invoice #<?php echo htmlspecialchars($invoice['invoice_number']); ?></h4>
            <p style="color: var(--text-secondary);">Paket: <?php echo htmlspecialchars($invoice['package_name'] ?? '-'); ?></p>
            <p style="color: var(--text-secondary);">Jatuh Tempo: <?php echo formatDate($invoice['due_date']); ?></p>
            <p style="font-size: 1.5rem; font-weight: bold; color: var(--neon-cyan);">
                Total: <?php echo formatCurrency($invoice['amount']); ?>
            </p>
        </div>
        
        <?php if ($invoice['status'] === 'paid'): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i> Invoice ini sudah dibayar!
            </div>
        <?php elseif ($invoice['status'] === 'pending'): ?>
            <div class="alert alert-warning" style="background: rgba(255,165,0,0.1); border: 1px solid orange; color: orange;">
                <i class="fas fa-clock"></i> Bukti Transfer Sedang Diverifikasi Admin.
            </div>
        <?php else: ?>
        
            <?php if (!$gatewayEnabled && !$qrisEnabled && !$manualEnabled): ?>
                <div class="alert alert-error">Metode pembayaran belum diaktifkan oleh admin.</div>
            <?php else:
                $defaultTab = $gatewayEnabled ? 'gateway' : ($qrisEnabled ? 'qris' : 'manual');
            ?>
                <!-- Tabs Control -->
                <div style="display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 25px;">
                    <?php if ($gatewayEnabled): ?>
                    <button class="btn tab-btn <?php echo $defaultTab === 'gateway' ? 'active-tab' : ''; ?>" onclick="switchTab('gateway')" id="btnTabGateway" type="button" style="flex:1; min-width: 150px;">
                        <i class="fas fa-bolt"></i> Bayar Otomatis (Instant)
                    </button>
                    <?php endif; ?>

                    <?php if ($qrisEnabled): ?>
                    <button class="btn tab-btn <?php echo $defaultTab === 'qris' ? 'active-tab' : ''; ?>" onclick="switchTab('qris')" id="btnTabQris" type="button" style="flex:1; min-width: 150px;">
                        <i class="fas fa-qrcode"></i> Bayar via QRIS
                    </button>
                    <?php endif; ?>
                    
                    <?php if ($manualEnabled): ?>
                    <button class="btn tab-btn <?php echo $defaultTab === 'manual' ? 'active-tab' : ''; ?>" onclick="switchTab('manual')" id="btnTabManual" type="button" style="flex:1; min-width: 150px;">
                        <i class="fas fa-university"></i> Transfer Manual
                    </button>
                    <?php endif; ?>
                </div>

                <!-- Gateway Form -->
                <?php if ($gatewayEnabled): ?>
                <div id="tabGateway" style="display: <?php echo $defaultTab === 'gateway' ? 'block' : 'none'; ?>;">
                    <form method="POST" onsubmit="return confirm('Apakah Anda yakin ingin melanjutkan pembayaran otomatis?');">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                        <input type="hidden" name="payment_type" value="gateway">
                        
                        <div class="form-group">
                            <label class="form-label">Pilih Channel Pembayaran</label>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 15px; margin-bottom: 20px;">
                                <?php if ($channelError): ?>
                                    <div class="alert alert-error" style="grid-column: 1/-1; background: rgba(255,0,0,0.1); border: 1px solid #ff0000; padding: 15px; border-radius: 8px; color: #ff6b6b; font-size: 0.9rem; margin-bottom: 10px;">
                                        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($channelError); ?>
                                    </div>
                                <?php elseif (empty($paymentMethods)): ?>
                                    <div class="alert alert-warning" style="grid-column: 1/-1; background: rgba(255,165,0,0.1); border: 1px solid orange; padding: 15px; border-radius: 8px; color: orange; font-size: 0.9rem;">
                                        <i class="fas fa-info-circle"></i> Tidak ada channel pembayaran aktif yang ditemukan di Tripay.
                                    </div>
                                <?php else: ?>
                                    <?php foreach ($paymentMethods as $method): ?>
                                        <div class="payment-method-option" 
                                             style="border: 2px solid var(--border-color); border-radius: 8px; padding: 15px; cursor: pointer; transition: all 0.3s; text-align: center; position: relative;"
                                             onclick="selectPaymentMethod(this, '<?php echo $method['code']; ?>')">
                                            <input type="radio" name="payment_method" value="<?php echo $method['code']; ?>" id="method_<?php echo $method['code']; ?>" style="opacity: 0; position: absolute; width: 1px; height: 1px;" required>
                                            <div style="margin-bottom: 8px;">
                                                <img src="<?php echo $method['icon_url']; ?>" alt="<?php echo $method['name']; ?>" style="height: 30px; filter: drop-shadow(0 0 5px rgba(255,255,255,0.2));">
                                            </div>
                                            <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-primary);">
                                                <?php echo $method['name']; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: 100%;">
                            <i class="fas fa-credit-card"></i> Lanjut Pembayaran Otomatis
                        </button>
                    </form>
                    
                    <?php if ($paymentLink): ?>
                        <div style="margin-top: 30px; padding: 20px; background: rgba(0, 245, 255, 0.1); border: 1px solid var(--neon-cyan); border-radius: 8px;">
                            <h4 style="color: var(--neon-cyan); margin-bottom: 15px;">
                                <i class="fas fa-external-link-alt"></i> Link Pembayaran
                            </h4>
                            <p style="color: var(--text-secondary); margin-bottom: 15px;">
                                Silakan klik link di bawah ini untuk melanjutkan:
                            </p>
                            <a href="<?php echo htmlspecialchars($paymentLink); ?>" target="_blank" class="btn btn-primary" style="display: inline-block; text-decoration: none; text-align: center;">
                                <i class="fas fa-external-link-alt"></i> Buka Layar Pembayaran
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <!-- QRIS Form -->
                <?php if ($qrisEnabled): ?>
                <div id="tabQris" style="display: <?php echo $defaultTab === 'qris' ? 'block' : 'none'; ?>;">
                    <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Apakah bukti pembayaran QRIS yang Anda pilih sudah benar?');">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                        <input type="hidden" name="payment_type" value="qris">

                        <div style="background: rgba(0, 255, 136, 0.05); padding: 20px; border-radius: 12px; border: 1px dashed var(--neon-green); margin-bottom: 20px; text-align: center;">
                            <h4 style="color: var(--neon-green); margin-bottom: 6px;"><i class="fas fa-qrcode"></i> Pembayaran QRIS</h4>
                            <div style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 12px;">
                                Merchant: <strong><?php echo htmlspecialchars($qrisConfig['merchant_name']); ?></strong>
                            </div>

                            <div style="display: inline-block; background: #ffffff; padding: 14px; border-radius: 12px; margin-bottom: 14px;">
                                <?php if ($qrisDynamicPayload !== ''): ?>
                                    <img id="qrisRenderImg" src="../api/qris_render.php?invoice_id=<?php echo (int)$invoiceId; ?>&t=<?php echo time(); ?>" alt="QRIS Pembayaran" style="width: 230px; height: 230px; display: block; margin: 0 auto;" onerror="fallbackQrisJs()">
                                    <div id="qrisJsFallback" style="display: none;"></div>
                                <?php elseif ($qrisConfig['image'] !== ''): ?>
                                    <img src="../<?php echo htmlspecialchars($qrisConfig['image']); ?>" alt="QRIS Pembayaran" style="width: 230px; height: 230px; object-fit: contain; display: block; margin: 0 auto;">
                                <?php endif; ?>
                            </div>

                            <div style="margin-bottom: 12px;">
                                <div style="max-width: 340px; margin: 0 auto 10px auto; background: rgba(0,0,0,0.22); border-radius: 10px; padding: 10px 14px; font-size: 0.85rem; text-align: left;">
                                    <div style="display: flex; justify-content: space-between; color: var(--text-secondary);">
                                        <span>Tagihan Paket:</span>
                                        <span><?php echo formatCurrency($invoice['amount']); ?></span>
                                    </div>
                                    <?php if ($qrisConfig['fee'] > 0): ?>
                                    <div style="display: flex; justify-content: space-between; color: var(--text-secondary); margin-top: 4px;">
                                        <span>Biaya Admin QRIS:</span>
                                        <span>+ <?php echo formatCurrency($qrisConfig['fee']); ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($qrisUniqueDiscount > 0): ?>
                                    <div style="display: flex; justify-content: space-between; color: var(--neon-green); margin-top: 4px;">
                                        <span>Kode Unik QRIS (Statis):</span>
                                        <span>- <?php echo formatCurrency($qrisUniqueDiscount); ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size: 0.85rem; color: var(--text-secondary);">Total Scan / Bayar QRIS:</div>
                                <div style="font-size: 1.5rem; font-weight: 800; color: var(--neon-cyan);"><?php echo formatCurrency($qrisTotalAmount); ?></div>
                                <?php if ($qrisUniqueDiscount > 0 && $qrisDynamicPayload === ''): ?>
                                    <small style="color: var(--neon-green); display: block; margin-top: 4px;">Masukkan tepat nominal <strong><?php echo formatCurrency($qrisTotalAmount); ?></strong> saat scan QRIS.</small>
                                <?php endif; ?>
                            </div>

                            <p style="color: var(--text-secondary); font-size: 0.85rem; margin: 0;">
                                <?php echo nl2br(htmlspecialchars($qrisConfig['instructions'])); ?>
                            </p>
                        </div>

                        <div class="form-group" style="margin-top: 15px;">
                            <label class="form-label" style="font-weight: bold; color: var(--neon-green);"><i class="fas fa-upload"></i> Upload Bukti Pembayaran QRIS (Wajib)</label>
                            <input type="file" name="payment_proof" accept="image/*,.pdf" required
                                style="width: 100%; padding: 12px; background: rgba(0,0,0,0.2); border: 1px solid var(--border-color); border-radius: 8px; color: var(--text-primary); cursor: pointer;">
                            <small style="color: var(--text-muted); display:block; margin-top:5px;">Screenshot bukti transfer / pembayaran QRIS berhasil. Format JPG/PNG/PDF max 5MB.</small>
                        </div>

                        <button type="submit" class="btn" style="width: 100%; background: linear-gradient(135deg, #10b981, #059669);">
                            <i class="fas fa-paper-plane"></i> Kirim Bukti Pembayaran QRIS
                        </button>
                    </form>
                </div>
                <?php endif; ?>

                <!-- Manual Form -->
                <?php if ($manualEnabled): ?>
                <div id="tabManual" style="display: <?php echo $defaultTab === 'manual' ? 'block' : 'none'; ?>;">
                    <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Apakah bukti transfer yang Anda pilih sudah benar?');">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCsrfToken(); ?>">
                        <input type="hidden" name="payment_type" value="manual">
                        
                        <div style="background: rgba(0,0,0,0.3); padding: 20px; border-radius: 8px; border: 1px dashed var(--neon-cyan); margin-bottom: 20px;">
                            <h4 style="color: var(--neon-cyan); margin-bottom: 10px;">Instruksi Transfer:</h4>
                            <p style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 10px;">Silakan transfer sesuai Nominal Invoice (<b><?php echo formatCurrency($invoice['amount']); ?></b>) ke salah satu rekening berikut:</p>
                            <pre style="background: transparent; color: var(--text-primary); font-family: monospace; font-size: 1rem; white-space: pre-wrap; margin: 0; padding: 10px; border-left: 3px solid #00ff00; background: rgba(0,255,0,0.05);"><?php echo htmlspecialchars($bankInfo); ?></pre>
                        </div>

                        <div class="form-group" style="margin-top: 15px;">
                            <label class="form-label" style="font-weight: bold; color: var(--neon-green);"><i class="fas fa-upload"></i> Upload Bukti Transaksi (Wajib)</label>
                            <input type="file" name="payment_proof" accept="image/*,.pdf" required
                                style="width: 100%; padding: 12px; background: rgba(0,0,0,0.2); border: 1px solid var(--border-color); border-radius: 8px; color: var(--text-primary); cursor: pointer;">
                            <small style="color: var(--text-muted); display:block; margin-top:5px;">Foto Struk ATM, Screenshot M-Banking, atau struk minimarket. Format JPG/PNG/PDF max 5MB.</small>
                        </div>
                        
                        <button type="submit" class="btn" style="width: 100%; background: linear-gradient(135deg, #10b981, #059669);">
                            <i class="fas fa-paper-plane"></i> Kirim Bukti Transfer
                        </button>
                    </form>
                </div>
                <?php endif; ?>

            <?php endif; ?>
        <?php endif; ?>
        
        <div style="margin-top: 40px; text-align: center; font-size: 0.8rem; color: var(--text-secondary);">
            Dengan melakukan pembayaran, Anda menyetujui <a href="#" onclick="openModal('tosModal'); return false;" style="color: var(--neon-cyan);">Syarat & Ketentuan</a>
        </div>
        
        <div style="margin-top: 20px;">
            <a href="dashboard.php" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i> Kembali ke Dashboard
            </a>
        </div>
    </div>
</div>

<!-- TOS Modal omitted for brevity, logic remains the same -->
<div id="tosModal" style="display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.8); z-index: 1000; align-items: center; justify-content: center;">
    <div style="background: var(--bg-card); width: 600px; max-width: 90%; max-height: 80vh; overflow-y: auto; padding: 25px; border-radius: 12px; border: 1px solid var(--border-color);">
        <div style="display: flex; justify-content: space-between; margin-bottom: 20px;">
            <h3 style="color: var(--neon-cyan);">Syarat & Ketentuan</h3>
            <button onclick="closeModal('tosModal')" style="background: none; border: none; color: var(--text-secondary); font-size: 1.5rem; cursor: pointer;">&times;</button>
        </div>
        <div style="color: var(--text-primary); line-height: 1.6;">
            <p>1. Transaksi Manual wajib direview oleh tim Admin dan akan diproses maksimal 1x24 jam.</p>
            <p>2. Pastikan nominal transfer sesuai agar proses aktivasi berjalan lancar.</p>
        </div>
    </div>
</div>

<style>
.card { background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 12px; padding: 20px; }
.card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); }
.card-title { font-size: 1.1rem; font-weight: 600; color: var(--neon-cyan); }
.form-group { margin-bottom: 20px; }
.form-label { display: block; margin-bottom: 8px; font-weight: 600; color: var(--text-secondary); }
.btn { padding: 10px 20px; border: none; border-radius: 8px; font-size: 0.9rem; font-weight: 600; cursor: pointer; color: #fff; background: linear-gradient(135deg, #00f5ff 0%, #bf00ff 100%); transition: all 0.3s; display: inline-block; text-decoration: none; }
.btn-secondary { background: transparent; border: 1px solid var(--border-color); color: var(--text-primary); }
.alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }
.alert-success { background: rgba(0, 255, 0, 0.1); border: 1px solid #00ff00; color: #00ff00; }
.alert-error { background: rgba(255, 0, 0, 0.1); border: 1px solid #ff0000; color: #ff0000; }

.tab-btn { background: rgba(255,255,255,0.05); color: var(--text-primary); border: 1px solid transparent; }
.tab-btn.active-tab { background: linear-gradient(135deg, #00f5ff 0%, #0088cc 100%); border-color: var(--neon-cyan); color: #fff; box-shadow: 0 0 15px rgba(0,245,255,0.3); }
</style>

<script>
function fallbackQrisJs() {
    const img = document.getElementById('qrisRenderImg');
    const box = document.getElementById('qrisJsFallback');
    if (!img || !box) return;
    img.style.display = 'none';
    box.style.display = 'block';
    const payload = <?php echo json_encode($qrisDynamicPayload); ?>;
    if (!payload) return;
    const s = document.createElement('script');
    s.src = 'https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js';
    s.onload = function() {
        box.innerHTML = '';
        new QRCode(box, { text: payload, width: 220, height: 220 });
    };
    document.head.appendChild(s);
}

function selectPaymentMethod(el, methodCode) {
    document.querySelectorAll('input[name="payment_method"]').forEach(input => { input.checked = false; });
    document.getElementById('method_' + methodCode).checked = true;
    document.querySelectorAll('.payment-method-option').forEach(item => { item.style.borderColor = 'var(--border-color)'; });
    el.style.borderColor = 'var(--neon-cyan)';
}

function switchTab(tabName) {
    if(document.getElementById('tabGateway')) document.getElementById('tabGateway').style.display = 'none';
    if(document.getElementById('tabQris')) document.getElementById('tabQris').style.display = 'none';
    if(document.getElementById('tabManual')) document.getElementById('tabManual').style.display = 'none';
    
    if(document.getElementById('btnTabGateway')) document.getElementById('btnTabGateway').classList.remove('active-tab');
    if(document.getElementById('btnTabQris')) document.getElementById('btnTabQris').classList.remove('active-tab');
    if(document.getElementById('btnTabManual')) document.getElementById('btnTabManual').classList.remove('active-tab');
    
    if(tabName === 'gateway' && document.getElementById('tabGateway')) {
        document.getElementById('tabGateway').style.display = 'block';
        document.getElementById('btnTabGateway').classList.add('active-tab');
    } else if(tabName === 'qris' && document.getElementById('tabQris')) {
        document.getElementById('tabQris').style.display = 'block';
        document.getElementById('btnTabQris').classList.add('active-tab');
    } else if(document.getElementById('tabManual')) {
        document.getElementById('tabManual').style.display = 'block';
        document.getElementById('btnTabManual').classList.add('active-tab');
    }
}

function openModal(modalId) { document.getElementById(modalId).style.display = 'flex'; }
function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
window.onclick = function(e) { if (e.target.id === 'tosModal') closeModal('tosModal'); }
</script>

<?php
$content = ob_get_clean();
require_once '../includes/customer_layout.php';
