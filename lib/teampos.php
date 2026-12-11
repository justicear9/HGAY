<?php
/**
 * Push paid / pay-on-delivery orders into the TeamPOS hgay workspace.
 */
declare(strict_types=1);

function hgay_teampos_config(): array
{
    static $loaded = false;
    if (! $loaded) {
        $path = dirname(__DIR__) . '/config/teampos.php';
        if (is_file($path)) {
            require_once $path;
        }
        $loaded = true;
    }

    return [
        'enabled' => defined('TEAMPOS_HGAY_ENABLED') ? (bool) TEAMPOS_HGAY_ENABLED : false,
        'url' => defined('TEAMPOS_HGAY_URL') ? (string) TEAMPOS_HGAY_URL : '',
        'secret' => defined('TEAMPOS_HGAY_SECRET') ? (string) TEAMPOS_HGAY_SECRET : '',
        'timeout' => defined('TEAMPOS_HGAY_TIMEOUT') ? (int) TEAMPOS_HGAY_TIMEOUT : 8,
    ];
}

/**
 * @return array{ok: bool, skipped: bool, created: bool, sale_id: int|null, number: string|null, error: string, http: int}
 */
function hgay_teampos_push_order(PDO $pdo, int $orderId): array
{
    $cfg = hgay_teampos_config();
    $empty = [
        'ok' => false,
        'skipped' => false,
        'created' => false,
        'sale_id' => null,
        'number' => null,
        'error' => '',
        'http' => 0,
    ];

    if (! $cfg['enabled'] || $cfg['url'] === '' || $cfg['secret'] === '') {
        return array_merge($empty, ['ok' => true, 'skipped' => true, 'error' => 'TeamPOS push disabled or not configured.']);
    }

    $stmt = $pdo->prepare('
        SELECT id, name, email, phone_full, quantity, amount_pesewas, currency, status,
               paystack_reference, delivery_country, delivery_region, delivery_address,
               delivery_postcode, created_at, updated_at
        FROM orders
        WHERE id = ?
        LIMIT 1
    ');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (! is_array($order)) {
        return array_merge($empty, ['error' => 'Order not found.']);
    }

    $status = (string) ($order['status'] ?? '');
    if (! in_array($status, ['paid', 'confirmed'], true)) {
        return array_merge($empty, ['ok' => true, 'skipped' => true, 'error' => 'Order not paid/confirmed.']);
    }

    $delivery = trim(implode(' · ', array_filter([
        (string) ($order['delivery_country'] ?? ''),
        (string) ($order['delivery_region'] ?? ''),
        (string) ($order['delivery_address'] ?? ''),
        (string) ($order['delivery_postcode'] ?? ''),
    ], fn ($part) => $part !== '')));

    $soldAt = (string) ($order['updated_at'] ?? $order['created_at'] ?? '');
    if ($soldAt !== '') {
        try {
            $soldAt = (new DateTimeImmutable($soldAt))->format(DateTimeInterface::ATOM);
        } catch (Throwable $e) {
            $soldAt = gmdate('c');
        }
    } else {
        $soldAt = gmdate('c');
    }

    $payload = [
        'order_id' => (int) $order['id'],
        'name' => (string) $order['name'],
        'email' => (string) $order['email'],
        'phone' => (string) ($order['phone_full'] ?? ''),
        'quantity' => (int) $order['quantity'],
        'amount_pesewas' => (int) $order['amount_pesewas'],
        'currency' => (string) ($order['currency'] ?? 'GHS'),
        'status' => $status,
        'payment_reference' => $order['paystack_reference'] !== null && $order['paystack_reference'] !== ''
            ? (string) $order['paystack_reference']
            : null,
        'sold_at' => $soldAt,
        'delivery_note' => $delivery !== '' ? $delivery : null,
    ];

    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (! is_string($body) || $body === '') {
        return array_merge($empty, ['error' => 'Could not encode payload.']);
    }

    $signature = hash_hmac('sha256', $body, $cfg['secret']);
    $timeout = max(3, min(30, $cfg['timeout']));

    $ch = curl_init($cfg['url']);
    if ($ch === false) {
        return array_merge($empty, ['error' => 'Could not start HTTP client.']);
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Hgay-Signature: '.$signature,
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
    ]);

    $response = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $logDir = dirname(__DIR__) . '/logs';
    if (! is_dir($logDir)) {
        @mkdir($logDir, 0700, true);
    }
    if (is_dir($logDir)) {
        @file_put_contents(
            $logDir . '/teampos.log',
            gmdate('c')
                .' order='.$orderId
                .' http='.$http
                .' errno='.$errno
                .' body='.(is_string($response) ? substr($response, 0, 500) : '')
                .' error='.$error
                .PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    if ($errno !== 0) {
        return array_merge($empty, ['error' => $error !== '' ? $error : 'HTTP error', 'http' => $http]);
    }

    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($http >= 200 && $http < 300 && is_array($decoded)) {
        return [
            'ok' => true,
            'skipped' => false,
            'created' => (bool) ($decoded['created'] ?? ($http === 201)),
            'sale_id' => isset($decoded['sale_id']) ? (int) $decoded['sale_id'] : null,
            'number' => isset($decoded['number']) ? (string) $decoded['number'] : null,
            'error' => '',
            'http' => $http,
        ];
    }

    $message = is_array($decoded) && isset($decoded['message'])
        ? (string) $decoded['message']
        : ('TeamPOS HTTP '.$http);

    return array_merge($empty, ['error' => $message, 'http' => $http]);
}

/**
 * Fire-and-forget wrapper so customer confirmation is never blocked by TeamPOS.
 */
function hgay_teampos_push_order_safe(PDO $pdo, int $orderId): void
{
    try {
        hgay_teampos_push_order($pdo, $orderId);
    } catch (Throwable $e) {
        error_log('hgay_teampos_push_order_safe: '.$e->getMessage());
        $logDir = dirname(__DIR__) . '/logs';
        if (is_dir($logDir) || @mkdir($logDir, 0700, true)) {
            @file_put_contents(
                $logDir . '/teampos.log',
                gmdate('c').' order='.$orderId.' exception='.$e->getMessage().PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        }
    }
}
