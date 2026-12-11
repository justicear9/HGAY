<?php
/**
 * One-time / repeatable backfill: push paid + confirmed HGAY orders to TeamPOS.
 *
 * Usage (from HGAY root):
 *   php scripts/push_orders_to_teampos.php
 *   php scripts/push_orders_to_teampos.php --since=2026-01-01
 *   php scripts/push_orders_to_teampos.php --dry-run
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/lib/teampos.php';

$dryRun = in_array('--dry-run', $argv, true);
$since = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--since=')) {
        $since = substr($arg, 8);
    }
}

$pdo = dbConnection();
$sql = "SELECT id, status, created_at FROM orders WHERE status IN ('paid', 'confirmed')";
$params = [];
if ($since !== null && $since !== '') {
    $sql .= ' AND created_at >= ?';
    $params[] = $since;
}
$sql .= ' ORDER BY id ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo 'Found '.count($rows)." order(s) to push.\n";
if ($dryRun) {
    foreach ($rows as $row) {
        echo 'dry-run #'.$row['id'].' '.$row['status'].' '.$row['created_at'].PHP_EOL;
    }
    exit(0);
}

$ok = 0;
$fail = 0;
$skip = 0;

foreach ($rows as $row) {
    $id = (int) $row['id'];
    $result = hgay_teampos_push_order($pdo, $id);
    if ($result['skipped']) {
        $skip++;
        echo "skip #{$id}: {$result['error']}\n";
        continue;
    }
    if ($result['ok']) {
        $ok++;
        $label = $result['created'] ? 'created' : 'exists';
        echo "ok #{$id} {$label} sale={$result['number']}\n";
        continue;
    }
    $fail++;
    echo "fail #{$id}: {$result['error']} (http {$result['http']})\n";
}

echo "Done. ok={$ok} fail={$fail} skip={$skip}\n";
exit($fail > 0 ? 1 : 0);
