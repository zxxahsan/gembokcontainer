import express from 'express';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import axios from 'axios';
import pino from 'pino';
import QRCode from 'qrcode';
import qrcodeTerminal from 'qrcode-terminal';
import makeWASocket, {
    DisconnectReason,
    useMultiFileAuthState,
    fetchLatestBaileysVersion
} from '@whiskeysockets/baileys';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const PORT = parseInt(process.env.WA_SERVICE_PORT || '3777', 10);
const HOST = process.env.WA_SERVICE_HOST || '127.0.0.1';
const SESSION_DIR = process.env.WA_SESSION_DIR || path.join(__dirname, 'session');
const WEBHOOK_URL = process.env.WA_WEBHOOK_URL || 'http://127.0.0.1/webhooks/whatsapp.php';
const WA_LOG_LEVEL = process.env.WA_LOG_LEVEL || 'silent';
const RECONNECT_DELAY_MS = parseInt(process.env.WA_RECONNECT_DELAY_MS || '5000', 10);

const app = express();
app.use(express.json({ limit: '2mb' }));

let sock = null;
let isConnecting = false;
let reconnectTimer = null;
let manualStop = false;

const waState = {
    connected: false,
    status: 'disconnected', // disconnected | connecting | qr_code | connected | logged_out
    qrCode: null,
    qrDataUrl: null,
    phoneNumber: null,
    pushName: null,
    connectedSince: null,
    lastError: null
};

function ensureSessionDir() {
    if (!fs.existsSync(SESSION_DIR)) {
        fs.mkdirSync(SESSION_DIR, { recursive: true });
    }
}

function hasExistingSession() {
    return fs.existsSync(path.join(SESSION_DIR, 'creds.json'));
}

function clearSessionDir() {
    if (!fs.existsSync(SESSION_DIR)) return;
    const entries = fs.readdirSync(SESSION_DIR);
    for (const entry of entries) {
        const fullPath = path.join(SESSION_DIR, entry);
        fs.rmSync(fullPath, { recursive: true, force: true });
    }
}

function clearReconnectTimer() {
    if (reconnectTimer) {
        clearTimeout(reconnectTimer);
        reconnectTimer = null;
    }
}

function resetState(status = 'disconnected', lastError = null) {
    waState.connected = false;
    waState.status = status;
    waState.qrCode = null;
    waState.qrDataUrl = null;
    waState.phoneNumber = null;
    waState.pushName = null;
    waState.connectedSince = null;
    waState.lastError = lastError;
}

function formatJid(target) {
    const raw = String(target || '').trim();
    if (!raw) return '';
    if (raw.endsWith('@s.whatsapp.net') || raw.endsWith('@g.us') || raw.endsWith('@lid')) {
        return raw;
    }
    let digits = raw.replace(/\D/g, '');
    if (!digits) return '';
    if (digits.startsWith('0')) {
        digits = '62' + digits.slice(1);
    } else if (!digits.startsWith('62') && /^8\d{7,13}$/.test(digits)) {
        digits = '62' + digits;
    }
    return `${digits}@s.whatsapp.net`;
}

function normalizePhoneDigits(raw) {
    let digits = String(raw || '').replace(/\D/g, '');
    if (!digits) return '';
    if (digits.startsWith('0')) {
        digits = '62' + digits.slice(1);
    }
    return digits;
}

function extractIncomingText(msg) {
    const content = msg?.message;
    if (!content) return '';

    if (typeof content.conversation === 'string') {
        return content.conversation;
    }
    if (content.extendedTextMessage?.text) {
        return content.extendedTextMessage.text;
    }
    if (content.imageMessage?.caption) {
        return content.imageMessage.caption;
    }
    if (content.videoMessage?.caption) {
        return content.videoMessage.caption;
    }
    if (content.buttonsResponseMessage?.selectedDisplayText) {
        return content.buttonsResponseMessage.selectedDisplayText;
    }
    if (content.listResponseMessage?.title) {
        return content.listResponseMessage.title;
    }
    if (content.ephemeralMessage?.message) {
        return extractIncomingText({ message: content.ephemeralMessage.message });
    }
    if (content.viewOnceMessage?.message) {
        return extractIncomingText({ message: content.viewOnceMessage.message });
    }
    return '';
}

function resolveSenderNumber(messageKey) {
    const remoteJid = messageKey?.remoteJid || '';
    let rawNumber = remoteJid.split('@')[0] || '';

    if (remoteJid.endsWith('@lid')) {
        if (messageKey?.remoteJidAlt && messageKey.remoteJidAlt.endsWith('@s.whatsapp.net')) {
            rawNumber = messageKey.remoteJidAlt.split('@')[0];
        } else if (messageKey?.participant && messageKey.participant.endsWith('@s.whatsapp.net')) {
            rawNumber = messageKey.participant.split('@')[0];
        }
    }

    return normalizePhoneDigits(rawNumber);
}

async function forwardIncomingToWebhook(message) {
    const remoteJid = message?.key?.remoteJid || '';
    if (!remoteJid || remoteJid === 'status@broadcast' || remoteJid.endsWith('@g.us')) {
        return;
    }

    const text = extractIncomingText(message).trim();
    if (!text) return;

    const sender = resolveSenderNumber(message.key);
    if (!sender) return;

    try {
        const headers = {
            'Content-Type': 'application/json',
            'X-Local-Wa-Service': '1'
        };
        if (process.env.WHATSAPP_TOKEN) {
            headers['X-WhatsApp-Token'] = process.env.WHATSAPP_TOKEN;
        }

        await axios.post(
            WEBHOOK_URL,
            {
                type: 'message_received',
                sender,
                from: sender,
                remoteJid,
                text,
                message: text
            },
            { headers, timeout: 15000 }
        );
    } catch (err) {
        console.error('[WA-SERVICE] Webhook forward failed:', err.message);
    }
}

async function closeCurrentSocket({ logout = false } = {}) {
    clearReconnectTimer();
    const currentSock = sock;
    sock = null;
    isConnecting = false;

    if (!currentSock) return;

    try {
        if (logout) {
            await currentSock.logout();
        }
    } catch (err) {
        // Ignore logout errors when socket is already closing
    }

    try {
        currentSock.end(undefined);
    } catch (err) {
        // Ignore end errors
    }
}

async function connectToWhatsApp() {
    if (isConnecting) return sock;
    isConnecting = true;
    manualStop = false;
    clearReconnectTimer();

    try {
        ensureSessionDir();
        waState.status = 'connecting';
        waState.lastError = null;

        const { state, saveCreds } = await useMultiFileAuthState(SESSION_DIR);

        let version = [2, 3000, 1023223821];
        try {
            const versionResult = await fetchLatestBaileysVersion();
            if (Array.isArray(versionResult)) {
                version = versionResult;
            } else if (versionResult && Array.isArray(versionResult.version)) {
                version = versionResult.version;
            }
        } catch (err) {
            console.warn('[WA-SERVICE] Using fallback WhatsApp Web version:', err.message);
        }

        const logger = pino({ level: WA_LOG_LEVEL });
        const socket = makeWASocket({
            auth: state,
            logger,
            browser: ['GEMBOK Local WhatsApp', 'Chrome', '1.0.0'],
            connectTimeoutMs: 60000,
            qrTimeout: 40000,
            defaultQueryTimeoutMs: 30000,
            retryRequestDelayMs: 1000,
            version
        });

        sock = socket;

        socket.ev.on('creds.update', saveCreds);

        socket.ev.on('connection.update', async (update) => {
            if (sock !== socket) return;

            const { connection, lastDisconnect, qr } = update;

            if (qr) {
                waState.connected = false;
                waState.status = 'qr_code';
                waState.qrCode = qr;
                waState.phoneNumber = null;
                waState.connectedSince = null;
                try {
                    waState.qrDataUrl = await QRCode.toDataURL(qr, { width: 280, margin: 2 });
                } catch (qrErr) {
                    waState.qrDataUrl = null;
                }
                console.log('[WA-SERVICE] QR Code ready to scan');
                qrcodeTerminal.generate(qr, { small: true });
            }

            if (connection === 'open') {
                isConnecting = false;
                waState.connected = true;
                waState.status = 'connected';
                waState.qrCode = null;
                waState.qrDataUrl = null;
                waState.phoneNumber = socket.user?.id ? socket.user.id.split(':')[0].split('@')[0] : null;
                waState.pushName = socket.user?.name || null;
                waState.connectedSince = new Date().toISOString();
                waState.lastError = null;
                console.log(`[WA-SERVICE] Connected as ${waState.phoneNumber || 'unknown'}`);
            } else if (connection === 'close') {
                isConnecting = false;
                const statusCode = lastDisconnect?.error?.output?.statusCode;
                const errorMessage = lastDisconnect?.error?.message || null;
                const isLoggedOut = statusCode === DisconnectReason.loggedOut;

                if (sock === socket) {
                    sock = null;
                }

                if (manualStop) {
                    resetState('disconnected', null);
                    return;
                }

                if (isLoggedOut) {
                    console.warn('[WA-SERVICE] Logged out from WhatsApp. Clearing session.');
                    clearSessionDir();
                    resetState('logged_out', 'Perangkat keluar / logout dari WhatsApp. Silakan scan QR ulang.');
                    return;
                }

                resetState('disconnected', errorMessage);
                console.log(`[WA-SERVICE] Connection closed (code: ${statusCode ?? 'unknown'}). Reconnecting in ${RECONNECT_DELAY_MS}ms...`);
                clearReconnectTimer();
                reconnectTimer = setTimeout(() => {
                    connectToWhatsApp().catch((err) => {
                        console.error('[WA-SERVICE] Reconnect failed:', err.message);
                    });
                }, RECONNECT_DELAY_MS);
            }
        });

        socket.ev.on('messages.upsert', async ({ messages, type }) => {
            if (type !== 'notify' || !Array.isArray(messages)) return;
            for (const msg of messages) {
                if (!msg?.key?.fromMe && msg?.message) {
                    forwardIncomingToWebhook(msg).catch((err) => {
                        console.error('[WA-SERVICE] Message handler error:', err.message);
                    });
                }
            }
        });

        return socket;
    } catch (err) {
        isConnecting = false;
        resetState('disconnected', err.message);
        console.error('[WA-SERVICE] Error connecting:', err.message);

        if (!manualStop) {
            clearReconnectTimer();
            reconnectTimer = setTimeout(() => {
                connectToWhatsApp().catch((e) => {
                    console.error('[WA-SERVICE] Retry connect failed:', e.message);
                });
            }, RECONNECT_DELAY_MS);
        }
        return null;
    }
}

app.get('/health', (req, res) => {
    res.json({
        ok: true,
        connected: waState.connected,
        status: waState.status
    });
});

app.get('/qr-png', async (req, res) => {
    const text = String(req.query.text || '').trim();
    if (!text || text.length > 2048) {
        return res.status(400).json({ success: false, message: 'Parameter text tidak valid.' });
    }
    try {
        const buffer = await QRCode.toBuffer(text, { width: 320, margin: 2 });
        res.setHeader('Content-Type', 'image/png');
        res.setHeader('Cache-Control', 'no-store');
        res.send(buffer);
    } catch (err) {
        res.status(500).json({ success: false, message: err.message });
    }
});

app.get('/status', (req, res) => {
    const autostart = req.query.autostart === '1' || req.query.autostart === 'true';
    if (autostart && !waState.connected && !isConnecting && waState.status === 'disconnected' && !manualStop) {
        connectToWhatsApp().catch((err) => {
            console.error('[WA-SERVICE] Autostart failed:', err.message);
        });
    }

    res.json({
        connected: waState.connected,
        status: waState.status,
        qr: waState.qrCode,
        qrDataUrl: waState.qrDataUrl,
        phoneNumber: waState.phoneNumber,
        pushName: waState.pushName,
        connectedSince: waState.connectedSince,
        lastError: waState.lastError,
        hasSession: hasExistingSession()
    });
});

app.post('/start', async (req, res) => {
    manualStop = false;
    if (!waState.connected && !isConnecting) {
        connectToWhatsApp().catch((err) => {
            console.error('[WA-SERVICE] Start failed:', err.message);
        });
    }
    res.json({
        success: true,
        status: waState.status,
        message: 'Koneksi WhatsApp lokal sedang dimulai.'
    });
});

app.post('/refresh-qr', async (req, res) => {
    try {
        manualStop = true;
        await closeCurrentSocket({ logout: false });
        clearSessionDir();
        resetState('connecting', null);

        manualStop = false;
        connectToWhatsApp().catch((err) => {
            console.error('[WA-SERVICE] Refresh QR connect failed:', err.message);
        });

        res.json({
            success: true,
            message: 'Sesi direset. QR Code baru sedang dibuat...'
        });
    } catch (err) {
        res.status(500).json({
            success: false,
            message: 'Gagal me-refresh QR: ' + err.message
        });
    }
});

app.post('/logout', async (req, res) => {
    try {
        manualStop = true;
        await closeCurrentSocket({ logout: true });
        clearSessionDir();
        resetState('disconnected', null);

        res.json({
            success: true,
            message: 'Sesi WhatsApp lokal berhasil diputuskan dan dihapus.'
        });
    } catch (err) {
        res.status(500).json({
            success: false,
            message: 'Gagal menghapus sesi: ' + err.message
        });
    }
});

app.post('/send-message', async (req, res) => {
    const rawNumber = req.body?.number ?? req.body?.phone ?? req.body?.to ?? '';
    const messageText = req.body?.message ?? req.body?.text ?? '';

    if (!rawNumber || !messageText) {
        return res.status(400).json({
            success: false,
            message: 'Parameter number dan message wajib diisi.'
        });
    }

    if (!sock || !waState.connected) {
        return res.status(503).json({
            success: false,
            message: 'WhatsApp Lokal belum terhubung. Silakan scan QR di menu WhatsApp terlebih dahulu.'
        });
    }

    const jid = formatJid(rawNumber);
    if (!jid) {
        return res.status(400).json({
            success: false,
            message: 'Format nomor tujuan tidak valid.'
        });
    }

    try {
        const sent = await sock.sendMessage(jid, { text: String(messageText) });
        res.json({
            success: true,
            jid,
            messageId: sent?.key?.id || null
        });
    } catch (err) {
        console.error('[WA-SERVICE] Send message error:', err.message);
        res.status(500).json({
            success: false,
            message: 'Gagal mengirim pesan WhatsApp: ' + err.message
        });
    }
});

app.get('/groups', async (req, res) => {
    if (!sock || !waState.connected) {
        return res.status(503).json({
            success: false,
            message: 'WhatsApp Lokal belum terhubung. Silakan scan QR terlebih dahulu.'
        });
    }

    try {
        const groupsMap = await Promise.race([
            sock.groupFetchAllParticipating(),
            new Promise((_, reject) => setTimeout(() => reject(new Error('Timeout mengambil daftar grup')), 10000))
        ]);

        const groups = Object.values(groupsMap || {}).map((g) => ({
            id: g.id,
            name: g.subject || 'Grup Tanpa Nama',
            participants: Array.isArray(g.participants) ? g.participants.length : 0
        }));

        groups.sort((a, b) => a.name.localeCompare(b.name));

        res.json({
            success: true,
            groups
        });
    } catch (err) {
        res.status(500).json({
            success: false,
            message: err.message || 'Gagal mengambil daftar grup'
        });
    }
});

app.listen(PORT, HOST, () => {
    console.log(`[WA-SERVICE] Listening on http://${HOST}:${PORT}`);
    ensureSessionDir();
    if (hasExistingSession()) {
        console.log('[WA-SERVICE] Existing session found, auto-connecting...');
        connectToWhatsApp().catch((err) => {
            console.error('[WA-SERVICE] Initial auto-connect failed:', err.message);
        });
    } else {
        console.log('[WA-SERVICE] No existing session. Waiting for QR scan trigger from admin panel.');
    }
});
