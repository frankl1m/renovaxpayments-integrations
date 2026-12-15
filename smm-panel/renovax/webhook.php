<?php
// Webhook of the RENOVAX Payments merchant. 5xx answers are retried, so errors that may pass use 503.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

ignore_user_abort(true);
header('Content-Type: application/json');

function rnx_answer(int $code, string $result): void
{
    http_response_code($code);
    exit(json_encode(['ok' => $code === 200, 'result' => $result]));
}

if (trim($cfg['renovax']['webhook_secret']) === '') {
    rnx_answer(503, 'webhook_secret_not_configured');
}
$event = RenovaxPaymentsClient::verifyWebhook(
    file_get_contents('php://input'),
    $_SERVER['HTTP_X_RENOVAX_SIGNATURE'] ?? '',
    $cfg['renovax']['webhook_secret']
);
if ($event === null) {
    rnx_answer(401, 'invalid_signature');
}
if (!isset($event['metadata']['smm_user_id'])) {
    rnx_answer(200, 'not_a_topup'); // another integration of the same merchant
}

$type    = (string) ($event['event_type'] ?? '');
$settled = $type === 'invoice.partial_settled' && ($event['status'] ?? '') === 'partially_settled';

try {
    $db = rnx_db($cfg);
    $db->beginTransaction();
    $find = $db->prepare('SELECT * FROM renovax_topups WHERE invoice_id = ? FOR UPDATE');
    $find->execute([(string) ($event['invoice_id'] ?? '')]);
    $topup = $find->fetch();
    if (!$topup) {
        rnx_answer(503, 'unknown_invoice'); // index.php may still be saving it
    }

    $credit = null;
    if (RenovaxPaymentsClient::isPaid($event)) {
        if (!RenovaxPaymentsClient::covers($event, $topup['amount'], $topup['currency'])) {
            rnx_answer(503, 'amount_mismatch');
        }
        $credit = $topup['amount'];
    } elseif ($settled) {
        // The merchant closed a short payment: credit what was received, after fees.
        $credit = $event['amount_net_fiat']
            ?? (($event['currency'] ?? '') === $topup['currency'] ? ($event['amount_net'] ?? null) : null);
        if (!is_numeric($credit) || $credit <= 0) {
            rnx_answer(503, 'missing_amount');
        }
    }

    if ($credit !== null && $topup['credited'] !== null) {
        rnx_answer(200, 'already_credited');
    }
    if ($credit !== null) {
        $table   = rnx_name($cfg, 'table');
        $balance = rnx_name($cfg, 'balance');
        $update  = $db->prepare("UPDATE $table SET $balance = $balance + ? WHERE " . rnx_name($cfg, 'id') . ' = ?');
        $update->execute([$credit, $topup['user_id']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('user ' . $topup['user_id'] . ' not found');
        }
        $db->prepare('UPDATE renovax_topups SET credited = ?, tx_hash = ? WHERE invoice_id = ?')
            ->execute([$credit, $event['tx_hash'] ?? null, $topup['invoice_id']]);
    }
    // A late "expired" must not hide a payment; a refund is recorded, but the balance is left to the admin.
    if ($credit !== null || $topup['credited'] === null || $type === 'invoice.refunded') {
        $db->prepare('UPDATE renovax_topups SET status = ? WHERE invoice_id = ?')
            ->execute([substr((string) ($event['status'] ?? $topup['status']), 0, 32), $topup['invoice_id']]);
    }
    $db->commit();
} catch (Throwable $e) {
    error_log('[renovax] webhook: ' . $e->getMessage());
    rnx_answer(503, 'temporary_error');
}
rnx_answer(200, $credit !== null ? 'credited' : 'recorded');
