<?php
/**
 * 补齐 2026-11 起“一单多拍（project_order_payments）”订单漏计的关联付款实收：
 * 1. 对仍为 draft 的多付款订单，按合并实付证据重新跑自动审核（pa_check_order）。
 * 2. 对已 approved 但实收小于合并实付（且合并实付精准等于售价、无告警）的未锁定订单：
 *    - 优先通过“撤销审核 → 补记关联付款实收 → 重新审核回原月份”刷新快照（保证快照收入与实收完全一致）；
 *    - 若订单已有结算申请或归属月已锁，则只补记实收并通过 ps_post_adjustment 补差额。
 * 用法：
 *   php tools/fix_multi_payment_receipts_202612.php          # 预览（不落库）
 *   php tools/fix_multi_payment_receipts_202612.php --apply  # 执行
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once file_exists(__DIR__ . '/../includes/ProjectAutoReview.php')
    ? __DIR__ . '/../includes/ProjectAutoReview.php'
    : 'includes/ProjectAutoReview.php';
require_once file_exists(__DIR__ . '/../includes/ProjectOrderPayments.php')
    ? __DIR__ . '/../includes/ProjectOrderPayments.php'
    : 'includes/ProjectOrderPayments.php';

$apply = in_array('--apply', $argv, true);
$since = '2026-11-01';
$pdo = db();
$actor = ['type' => 'system', 'id' => 0, 'role' => 'finance'];

$orders = $pdo->prepare("
    SELECT DISTINCT o.*
    FROM project_orders o
    JOIN project_order_payments p ON p.order_id = o.id
    WHERE o.order_date >= ? AND o.settlement_status IN ('draft', 'approved')
    ORDER BY o.id
");
$orders->execute([$since]);
$list = $orders->fetchAll(PDO::FETCH_ASSOC);

echo ($apply ? '[APPLY]' : '[DRY-RUN]') . " Found " . count($list) . " multi-payment orders since $since\n";

foreach ($list as $o) {
    $oid = (int)$o['id'];
    if ($o['settlement_status'] === 'draft') {
        $res = pa_check_order($oid, $apply, $apply);
        echo sprintf("  [DRAFT] #%d %s (¥%s) -> state=%s applied=%s reasons=%s\n",
            $oid, $o['order_no'], $o['contract_amount'], $res['state'], $res['applied'] ? 'Y' : 'N',
            implode(',', array_column($res['reasons'], 'code')));
        continue;
    }

    // approved order: check if combined payment evidence > current receipt_amount and matches contract_amount
    $srcQ = $pdo->prepare('SELECT * FROM project_order_sources WHERE order_id=?');
    $srcQ->execute([$oid]);
    $source = $srcQ->fetch(PDO::FETCH_ASSOC) ?: [];
    $ev = pa_order_payment_evidence($o, $source, false);
    $contractCents = (int)round((float)$o['contract_amount'] * 100);
    $recCents = (int)round((float)$o['receipt_amount'] * 100);
    $paidCents = $ev['paid_cents'];
    if ($paidCents === null || $paidCents <= $recCents || !empty($ev['warnings']) || $paidCents !== $contractCents) {
        echo sprintf("  [SKIP APPROVED] #%d %s rec=%.2f paid=%s contract=%.2f warnings=%s\n",
            $oid, $o['order_no'], $recCents / 100, $paidCents === null ? 'NULL' : number_format($paidCents / 100, 2, '.', ''),
            $contractCents / 100, implode(',', array_keys($ev['warnings'])));
        continue;
    }
    $delta = round(($paidCents - $recCents) / 100, 2);
    $snapMonthQ = $pdo->prepare('SELECT DISTINCT payroll_month FROM project_commission_snapshots WHERE order_id=? LIMIT 1');
    $snapMonthQ->execute([$oid]);
    $payrollMonth = (string)($snapMonthQ->fetchColumn() ?: substr((string)$o['order_date'], 0, 7));

    if (!$apply) {
        echo sprintf("  [WOULD BACKFILL] #%d %s (%s) rec=%.2f -> %.2f (+%.2f), month=%s\n",
            $oid, $o['order_no'], $o['project_type'], $recCents / 100, $paidCents / 100, $delta, $payrollMonth);
        continue;
    }

    $pdo->beginTransaction();
    try {
        $note = sprintf('补记关联付款订单号实付差额（一单多拍合计 ¥%s）', number_format($paidCents / 100, 2, '.', ''));
        $mode = 'reapproved';
        try {
            // 先撤销审核再补记实收：避免 ps_recalculate_cash 在已审核状态下先自动生成调整、随后重审快照又重复计入
            ps_revoke_approval($oid, $actor, '一单多拍关联付款实收补齐，重算原月分成快照', 'finished');
            $pdo->prepare("INSERT INTO project_cash_movements (order_id,movement_type,amount,note,review_status,submitted_by_type,submitted_by_id,reviewed_at) VALUES (?,'receipt',?,?,'approved','system',0,NOW())")
                ->execute([$oid, $delta, $note]);
            ps_recalculate_cash($oid);
            ps_approve_order($oid, $actor, $payrollMonth);
        } catch (Throwable $revEx) {
            $mode = 'adjusted (' . $revEx->getMessage() . ')';
            $pdo->prepare("INSERT INTO project_cash_movements (order_id,movement_type,amount,note,review_status,submitted_by_type,submitted_by_id,reviewed_at) VALUES (?,'receipt',?,?,'approved','system',0,NOW())")
                ->execute([$oid, $delta, $note]);
            ps_recalculate_cash($oid);
        }
        ps_audit('order', $oid, 'multi_payment_receipt_backfill', $actor, ['delta' => $delta, 'total_receipt' => $paidCents / 100, 'mode' => $mode, 'month' => $payrollMonth]);
        $pdo->commit();
        echo sprintf("  [BACKFILLED] #%d %s (%s) +%.2f -> %.2f | mode=%s\n", $oid, $o['order_no'], $o['project_type'], $delta, $paidCents / 100, $mode);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo sprintf("  [ERROR] #%d %s: %s\n", $oid, $o['order_no'], $e->getMessage());
    }
}
