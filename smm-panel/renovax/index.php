<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

session_name('renovax_sid');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => strpos($cfg['public_url'], 'https://') === 0]);
session_start();
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));

$en   = $cfg['language'] === 'en';
$text = $en ? [
    'title' => 'Add funds', 'user' => 'Username or email', 'amount' => 'Amount', 'pay' => 'Continue to payment', 'back' => 'Back to the panel',
    'paid' => 'Payment received: your balance is already updated.',
    'wait' => 'We are confirming your payment. Your balance will be updated automatically.',
    'cancel' => 'The payment was not completed. You can try again.',
    'invalid' => 'Check the user and the amount (from %s to %s).',
    'expired' => 'The page expired. Try again.', 'limit' => 'Too many attempts. Wait a few minutes.', 'error' => 'The payment could not be started. Try again later.',
] : [
    'title' => 'Añadir saldo', 'user' => 'Usuario o correo', 'amount' => 'Importe', 'pay' => 'Continuar al pago', 'back' => 'Volver al panel',
    'paid' => 'Pago recibido: tu saldo ya está actualizado.',
    'wait' => 'Estamos confirmando tu pago. Tu saldo se actualizará automáticamente.',
    'cancel' => 'El pago no se completó. Puedes intentarlo de nuevo.',
    'invalid' => 'Revisa el usuario y el importe (de %s a %s).',
    'expired' => 'La página caducó. Inténtalo de nuevo.', 'limit' => 'Demasiados intentos. Espera unos minutos.', 'error' => 'No se pudo iniciar el pago. Inténtalo más tarde.',
];

/** Creates the invoice and returns its payment page, or sets $error to a key of $text. */
function rnx_start_topup(array $cfg, ?string &$error): ?string
{
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'expired';
        return null;
    }
    $login  = trim((string) ($_POST['user'] ?? ''));
    $amount = filter_var(str_replace(',', '.', trim((string) ($_POST['amount'] ?? ''))), FILTER_VALIDATE_FLOAT);
    $error  = 'invalid';
    if ($login === '' || strlen($login) > 190 || $amount === false) {
        return null;
    }
    $amount = round($amount, 2);
    if ($amount < $cfg['min_amount'] || $amount > $cfg['max_amount']) {
        return null;
    }

    $db    = rnx_db($cfg);
    $ip    = substr((string) ($_SERVER[$cfg['ip_header']] ?? $_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $count = $db->prepare('SELECT COUNT(*) FROM renovax_topups WHERE client_ip = ? AND created_at > NOW() - INTERVAL 10 MINUTE');
    $count->execute([$ip]);
    if ($count->fetchColumn() >= $cfg['max_per_ip']) {
        $error = 'limit';
        return null;
    }

    $byEmail = strpos($login, '@') !== false || ($cfg['users']['username'] ?? '') === '';
    $find    = $db->prepare('SELECT ' . rnx_name($cfg, 'id') . ' AS id, ' . rnx_name($cfg, 'email') . ' AS email FROM '
        . rnx_name($cfg, 'table') . ' WHERE ' . rnx_name($cfg, $byEmail ? 'email' : 'username') . ' = ? LIMIT 2');
    $find->execute([$login]);
    $users = $find->fetchAll();
    if (count($users) !== 1) {
        return null; // unknown, or the name belongs to more than one account
    }
    $user = $users[0];

    $error   = 'error';
    $client  = new RenovaxPaymentsClient($cfg['renovax']['api_base'], $cfg['renovax']['bearer_token'], 'RenovaxSMM/1.0');
    $invoice = $client->payableInvoice([
        'amount'           => number_format($amount, 2, '.', ''),
        'currency'         => $cfg['currency'],
        'client_remote_id' => 'smm-' . $user['id'] . '-' . bin2hex(random_bytes(8)),
        'success_url'      => $cfg['public_url'] . '/?status=ok',
        'cancel_url'       => $cfg['public_url'] . '/?status=cancel',
        'metadata'         => ['smm_user_id' => (string) $user['id']],
    ] + RenovaxPaymentsClient::buyerFields($user['email'], []));
    $db->prepare('INSERT INTO renovax_topups (invoice_id, user_id, amount, currency, client_ip) VALUES (?, ?, ?, ?, ?)')
        ->execute([$invoice['id'], $user['id'], number_format($amount, 2, '.', ''), $cfg['currency'], $ip]);
    $_SESSION['invoice'] = $invoice['id'];

    return $invoice['pay_url'];
}

$status = $_GET['status'] ?? '';
$error  = null;
$paid   = false;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $status = '';
        $payUrl = rnx_start_topup($cfg, $error);
        if ($payUrl !== null) {
            header('Location: ' . $payUrl, true, 303);
            exit;
        }
    } elseif ($status === 'ok' && isset($_SESSION['invoice'])) {
        $find = rnx_db($cfg)->prepare('SELECT credited FROM renovax_topups WHERE invoice_id = ?');
        $find->execute([$_SESSION['invoice']]);
        $paid = (bool) $find->fetchColumn();
    }
} catch (Throwable $e) {
    error_log('[renovax] top-up: ' . $e->getMessage());
    $error = 'error';
}
$waiting = $status === 'ok' && !$paid;
$h       = function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="<?= $en ? 'en' : 'es' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($waiting): ?><meta http-equiv="refresh" content="10"><?php endif ?>
    <title><?= $h($text['title']) ?></title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #101826; font: 16px/1.5 system-ui, sans-serif; color: #101826; }
        main { box-sizing: border-box; width: min(420px, 92vw); padding: 32px; border-radius: 16px; background: #fff; }
        img { display: block; margin: 0 auto; width: 64px; height: 64px; object-fit: contain; }
        h1 { margin: 12px 0 24px; font-size: 24px; text-align: center; }
        label { display: block; margin-bottom: 16px; font-weight: 600; }
        input { box-sizing: border-box; width: 100%; margin-top: 4px; padding: 12px; border: 1px solid #8a94a3; border-radius: 8px; font: inherit; }
        button { width: 100%; padding: 14px; border: 0; border-radius: 8px; background: #0b5ed7; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        p { padding: 12px; border-radius: 8px; background: #eef2f7; }
        .error { background: #fde8e8; color: #8a1414; }
        a { color: #0b5ed7; }
    </style>
</head>
<body>
<main>
    <img src="icon.png" alt="RENOVAX Payments">
    <h1><?= $h($text['title']) ?></h1>
    <?php if ($error !== null): ?>
        <p class="error" role="alert"><?= $h(sprintf($text[$error], $cfg['min_amount'], $cfg['max_amount'] . ' ' . $cfg['currency'])) ?></p>
    <?php elseif ($status === 'ok'): ?>
        <p role="status"><?= $h($text[$paid ? 'paid' : 'wait']) ?></p>
    <?php elseif ($status === 'cancel'): ?>
        <p role="status"><?= $h($text['cancel']) ?></p>
    <?php endif ?>
    <?php if ($status !== 'ok'): ?>
        <form method="post" action="./">
            <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf']) ?>">
            <label><?= $h($text['user']) ?>
                <input name="user" required maxlength="190" autocomplete="username" value="<?= $h($_POST['user'] ?? $_GET['user'] ?? '') ?>">
            </label>
            <label><?= $h($text['amount'] . ' (' . $cfg['currency'] . ')') ?>
                <input name="amount" required inputmode="decimal" value="<?= $h($_POST['amount'] ?? '') ?>">
            </label>
            <button><?= $h($text['pay']) ?></button>
        </form>
    <?php endif ?>
    <div style="margin-top: 20px; text-align: center"><a href="<?= $h($cfg['panel_url']) ?>"><?= $h($text['back']) ?></a></div>
</main>
</body>
</html>
