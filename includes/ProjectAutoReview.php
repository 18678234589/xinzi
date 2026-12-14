<?php
require_once __DIR__ . '/ProjectSettlement.php';
require_once __DIR__ . '/ProjectOrderSplit.php';
require_once __DIR__ . '/ProjectSiteProjects.php';
require_once __DIR__ . '/ProjectRefundTrash.php';
require_once __DIR__ . '/ProjectAutoReviewMath.php';
require_once __DIR__ . '/ProjectReviewPolicy.php';
require_once __DIR__ . '/ProjectOrderItems.php';

function pa_storage_available()
{
    static $available = null;
    if ($available === null) {
        try { db()->query('SELECT order_id FROM project_auto_reviews LIMIT 1'); $available = true; }
        catch (PDOException $e) { $available = false; }
    }
    return $available;
}

function pa_sources(array $order, array $source, $lock = false)
{
    $evidenceNo = trim((string)pos_evidence_order_no($order)); // 分单子单按原订单号核对店铺流水
    $refs = [$evidenceNo];
    $paymentReference = trim((string)($source['payment_reference'] ?? ''));
    if ($paymentReference !== '') $refs[] = $paymentReference;
    $refs = array_values(array_unique($refs));
    $base = "SELECT id,order_no,shop,raw_data FROM orders WHERE employee_id=0 AND order_scope='department' AND COALESCE(is_deleted,0)=0";
    // 先按订单号走索引；交易号只在订单日期前后一段时间内、且 raw_data 含该号码的流水里找，
    // 不再对全部店铺流水逐行解析 JSON（线上一次要 18 秒，导入后核对 25 单会触发网关超时）。
    $q = db()->prepare($base . ' AND order_no IN (' . implode(',', array_fill(0, count($refs), '?')) . ') ORDER BY id DESC LIMIT 40' . ($lock ? ' FOR UPDATE' : ''));
    $q->execute($refs);
    $found = [];
    foreach ($q->fetchAll() as $row) $found[(int)$row['id']] = $row;
    // 订单号已直接对上店铺流水时，交易号只是补充（原逻辑也只取直接匹配）；描述性文字（如“公司网报”）不是交易号，不必扫流水。
    $hasDirect = (bool)array_filter($found, function ($row) use ($evidenceNo) { return $row['order_no'] === $evidenceNo; });
    if ($paymentReference !== '' && !$hasDirect && preg_match('/[A-Za-z0-9]{10,}/', $paymentReference)) {
        $orderDate = (string)($order['order_date'] ?? '');
        $time = $orderDate !== '' ? strtotime($orderDate) : false;
        $window = $time ? ' AND order_date>=? AND order_date<=?' : '';
        $params = ['%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $paymentReference) . '%'];
        if ($time) array_push($params, date('Y-m-d', $time - 60 * 86400), date('Y-m-d', $time + 60 * 86400));
        $q = db()->prepare($base . ' AND raw_data LIKE ?' . $window . ' ORDER BY id DESC LIMIT 200');
        $q->execute($params);
        $candidates = [];
        foreach ($q->fetchAll() as $row) {
            $raw = json_decode((string)$row['raw_data'], true);
            if (!is_array($raw)) continue;
            foreach (['支付宝交易号', '微信交易号', '支付订单号', '交易流水号', '商家订单号'] as $field) {
                if (isset($raw[$field]) && trim((string)$raw[$field]) === $paymentReference) { $candidates[(int)$row['id']] = true; break; }
            }
        }
        $candidates = array_diff_key($candidates, $found);
        if ($candidates) {
            $ids = array_slice(array_keys($candidates), 0, 40);
            $q = db()->prepare($base . ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id DESC' . ($lock ? ' FOR UPDATE' : ''));
            $q->execute($ids);
            foreach ($q->fetchAll() as $row) $found[(int)$row['id']] = $row;
        }
    }
    krsort($found);
    $rows = [];
    foreach (array_slice($found, 0, 40, true) as $row) {
        $row['raw'] = json_decode((string)$row['raw_data'], true) ?: [];
        $row['matched_by_reference'] = $row['order_no'] !== $evidenceNo;
        unset($row['raw_data']);
        $rows[] = $row;
    }
    $direct = array_values(array_filter($rows, function ($row) use ($evidenceNo) { return $row['order_no'] === $evidenceNo; }));
    if ($direct) return $direct; // Full platform order number takes precedence over a combined payment reference.
    return $rows;
}

/**
 * 自动结算的分成归属月份：订单日期所在月份；但那个月份已经核算完毕（≤ 财务设置的“已核算至”月份）或已锁定的，
 * 订单是之后才完成 / 发货的，就算到最早还没核算的月份（上月没完成、这个月完成的，算在这个月，不会漏掉也不会改已结的月份）。
 */
function pa_payroll_month_for($orderDate, $today = null)
{
    $now = $today ? strtotime($today) : time();
    $month = substr((string)$orderDate, 0, 7);
    // 工资月自动截止：每月 payroll_close_day（默认 15）日之后，上个月就不再接收迟到的订单（发货 / 到账晚了的订单算进当月）；
    // 之前（含当天）上个月仍可补入。不需要财务每月手动设置。
    $closeDay = (int)ps_setting_get('payroll_close_day', 15); if ($closeDay < 1 || $closeDay > 28) $closeDay = 15;
    $floor = (int)date('j', $now) > $closeDay ? date('Y-m', $now) : date('Y-m', strtotime('first day of last month', $now));
    if ($month < $floor) $month = $floor;
    $settled = (string)ps_setting_get('refund_settled_through', '');
    if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $settled)) {
        $floor = date('Y-m', strtotime($settled . '-01 +1 month'));
        if ($month < $floor) $month = $floor;
    }
    return ps_next_open_month($month);
}

/**
 * 合并核对主订单号与关联付款订单号（project_order_payments）的店铺实付证据。
 * 一单多拍时，每个订单号独立取实付并求和；若某张关联单尚未对上流水且当前合计仍低于售价，阻断按部分实付误结算。
 */
function pa_order_payment_evidence(array $order, array $source, $lock = false)
{
    $shop = trim((string)($order['shop'] ?? ''));
    $asof = date('Y-m-d H:i:s');
    $biz = ps_business_normalize($order['project_type'] ?? '');
    $primary = pa_payment_evidence(pa_sources($order, $source, $lock), $shop, $asof, $biz);
    $orderId = (int)($order['id'] ?? 0);
    if ($orderId <= 0) return $primary;
    $extras = [];
    try {
        require_once __DIR__ . '/ProjectOrderPayments.php';
        $extras = pop_list($orderId);
    } catch (Throwable $e) {
        return $primary;
    }
    if (!$extras) return $primary;

    $totalPaid = $primary['paid_cents'] !== null ? (int)$primary['paid_cents'] : 0;
    $hasAnyPaid = $primary['paid_cents'] !== null;
    $refund = (int)$primary['refund_cents'];
    $matchedSources = (int)$primary['matched_sources'];
    $warnings = $primary['warnings'];
    $refs = [];
    $seenKeys = [];
    foreach ($primary['references'] as $ref) {
        $seenKeys[$ref['source_key']] = true;
        $refs[] = $ref;
    }
    $missingNos = [];
    $primaryNo = trim((string)pos_evidence_order_no($order));
    if ($primary['paid_cents'] === null && $primaryNo !== '' && substr($primaryNo, 0, 3) !== 'WX-') {
        $missingNos[] = $primaryNo;
    }
    foreach ($extras as $ex) {
        $payNo = trim((string)($ex['payment_no'] ?? ''));
        if ($payNo === '' || $payNo === $primaryNo) continue;
        $exOrder = ['id' => 0, 'order_no' => $payNo, 'shop' => $order['shop'] ?? '', 'order_date' => $order['order_date'] ?? '', 'project_type' => $order['project_type'] ?? ''];
        $ev = pa_payment_evidence(pa_sources($exOrder, [], $lock), $shop, $asof, $biz);
        $matchedSources += (int)$ev['matched_sources'];
        $refund += (int)$ev['refund_cents'];
        foreach ($ev['warnings'] as $wk => $wv) {
            if (!isset($warnings[$wk])) $warnings[$wk] = $wv;
        }
        foreach ($ev['references'] as $ref) {
            if (!isset($seenKeys[$ref['source_key']])) {
                $seenKeys[$ref['source_key']] = true;
                $refs[] = $ref;
            }
        }
        if ($ev['paid_cents'] !== null) {
            $totalPaid += (int)$ev['paid_cents'];
            $hasAnyPaid = true;
        } elseif (substr($payNo, 0, 3) !== 'WX-') {
            $missingNos[] = $payNo;
        }
    }
    $contractCents = (int)round((float)($order['contract_amount'] ?? 0) * 100);
    if ($missingNos && (!$hasAnyPaid || ($contractCents > 0 && $totalPaid < $contractCents))) {
        $warnings['linked_payment_missing'] = '关联付款订单号 ' . implode('、', $missingNos) . ' 尚未对上店铺实付流水，暂不按部分实付自动结算';
    }
    return [
        'paid_cents' => $hasAnyPaid ? $totalPaid : null,
        'refund_cents' => $refund,
        'references' => $refs,
        'warnings' => $warnings,
        'matched_sources' => $matchedSources,
    ];
}

function pa_context($orderId, $lock = false)
{
    $p = db();
    $q = $p->prepare('SELECT * FROM project_orders WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([(int)$orderId]); $order = $q->fetch();
    if (!$order) throw new RuntimeException('订单不存在');
    $q = $p->prepare('SELECT * FROM project_order_sources WHERE order_id=?' . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$orderId]); $source = $q->fetch() ?: [];
    $q = $p->prepare('SELECT * FROM project_order_resources WHERE order_id=?' . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$orderId]); $resource = $q->fetch() ?: [];
    // Lock dependent records before evaluating; recalculation and snapshot use the same transaction.
    foreach (['project_cash_movements', 'project_costs', 'project_participants', 'project_order_requests'] as $table) {
        if ($lock) { $q = $p->prepare("SELECT id FROM $table WHERE order_id=? FOR UPDATE"); $q->execute([$orderId]); $q->fetchAll(); }
    }
    $cash = ps_cash_movements($orderId); $costs = ps_costs($orderId); $people = ps_participants($orderId);
    $payment = pa_order_payment_evidence($order, $source, $lock);
    $site = psp_order($orderId);
    if ($site && count(psp_members((int)$site['root_order_id'])) > 1) $payment['warnings']['site_allocation'] = '同一付款对应多个网站项目，须由财务逐单分摊并确认，不自动把整笔实付记到任一项目';
    foreach ($payment['references'] as $reference) {
        $q = $p->prepare('SELECT order_id FROM project_auto_cash_evidence WHERE source_key=? AND order_id<>?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$reference['source_key'],$orderId]);
        if ($q->fetchColumn()) $payment['warnings']['source_reused']='实付来源已关联另一订单；合并付款需财务分摊，系统不会重复登记收款';
    }
    $virtual = $order;
    if ((float)$order['receipt_amount'] === 0.0 && $payment['paid_cents'] !== null) $virtual['receipt_amount'] = $payment['paid_cents'] / 100;
    $summary = ps_summary($virtual, $costs, $people);
    foreach ($summary['groups'] as &$group) {
        foreach ($group['people'] as &$person) if (!empty($person['rule'])) $person['rule']['review_allow_no_receipt'] = prp_allow_no_receipt('order', $person['rule']);
        unset($person);
    }
    unset($group);
    $reviewPolicy = prp_order_context($order);
    $q = $p->prepare("SELECT COUNT(*) FROM project_order_requests WHERE order_id=? AND status='pending'"); $q->execute([$orderId]); $requests = (int)$q->fetchColumn();
    $refundWhere = 'order_id=? OR order_no=?'; $refundParams = [$orderId, $order['order_no']];
    if (!empty($source['payment_reference'])) { $refundWhere .= ' OR source_payment_reference=?'; $refundParams[] = $source['payment_reference']; }
    $q = $p->prepare("SELECT id FROM project_refund_import_rows WHERE review_status='pending' AND ($refundWhere)" . prt_active_sql() . ($lock ? ' FOR UPDATE' : '')); $q->execute($refundParams); $refunds = count($q->fetchAll());
    $q = $p->prepare('SELECT COUNT(*) FROM project_commission_snapshots WHERE order_id=?'); $q->execute([$orderId]); $snapshots = (int)$q->fetchColumn();
    $q = $p->prepare('SELECT status FROM project_payroll_periods WHERE period=?' . ($lock ? ' FOR UPDATE' : '')); $q->execute([pa_payroll_month_for($order['order_date'])]); $period = $q->fetchColumn();
    return [
        'order' => $order, 'source' => $source, 'resource' => $resource, 'cash' => $cash, 'costs' => $costs, 'participants' => $people,
        'items' => poi_items($orderId),
        'summary' => $summary, 'payment' => $payment, 'catalog' => ps_business_catalog()[ps_business_normalize($order['project_type'])] ?? [],
        'pending_requests' => $requests, 'pending_refunds' => $refunds, 'snapshot_count' => $snapshots, 'period_status' => $period,
        'technical_count' => count(array_filter($people, function ($person) { return $person['commission_group'] === 'technical'; })),
        'later_refund' => ps_refund_later($orderId, $order['order_date']), 'today' => date('Y-m-d'),
        'monthly_income_required' => $reviewPolicy['monthly_income_required'],
        'monthly_allowance_rules' => $reviewPolicy['monthly_allowance_rules'],
    ];
}

function pa_evidence(array $ctx)
{
    $groups = [];
    foreach ($ctx['summary']['groups'] as $key => $group) {
        if (!$group['people']) continue;
        // Match the settlement snapshot's cent allocation, including pool rounding tails.
        $shares = ps_group_share_cents($group['people']);
        foreach ($group['people'] as $i => $person) {
            $amount = ($shares[$i] + (int)round(($person['calc']['subsidy'] ?? 0) * 100)) / 100;
            $groups[] = ['employee_id' => (int)$person['employee_id'], 'group' => $key, 'role' => $person['role_name'], 'rule_id' => (int)($person['rule']['id'] ?? 0), 'weight' => (float)$person['group_weight'], 'amount' => $amount, 'formula' => (string)($person['calc']['note'] ?? '')];
        }
    }
    return [
        'policy_version' => PA_POLICY_VERSION, 'order_id' => (int)$ctx['order']['id'], 'business' => $ctx['order']['project_type'],
        'order_month' => substr($ctx['order']['order_date'], 0, 7), 'delivery_status' => $ctx['order']['delivery_status'],
        'monthly_allowance_rules' => $ctx['monthly_allowance_rules'] ?? [],
        'monthly_income_required' => !empty($ctx['monthly_income_required']),
        'receipt' => (float)$ctx['order']['receipt_amount'], 'refund' => (float)$ctx['order']['refund_amount'],
        'direct_cost' => (float)$ctx['summary']['direct_cost'], 'service_fee' => (float)$ctx['summary']['service_fee'], 'income_for_calculation' => (float)$ctx['summary']['income'],
        'cash_ids' => array_map('intval', array_column($ctx['cash'], 'id')), 'cost_ids' => array_map('intval', array_column($ctx['costs'], 'id')),
        'payment' => $ctx['payment'], 'groups' => $groups, 'refund_period_note' => '沿用规则中心的跨月退款口径；跨月补扣待财务核验',
    ];
}

function pa_record(array $ctx, array $result, $applied = false)
{
    $evidence = pa_evidence($ctx);
    $json = json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $reasons = json_encode($result['reasons'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $fingerprint = hash('sha256', $json . $reasons . $result['state']);
    $q = db()->prepare('SELECT fingerprint,applied_at,state FROM project_auto_reviews WHERE order_id=?'); $q->execute([$ctx['order']['id']]); $old = $q->fetch();
    $state = $result['state'];
    if ($state === 'settled' && !empty($old['applied_at'])) $state = $old['state'] === 'spot_check' ? 'spot_check' : 'auto_passed';
    db()->prepare('INSERT INTO project_auto_reviews (order_id,state,policy_version,checked_row_version,checked_source_at,fingerprint,reasons_json,evidence_json,checked_at,applied_at) VALUES (?,?,?,?,?,?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE state=VALUES(state),policy_version=VALUES(policy_version),checked_row_version=VALUES(checked_row_version),checked_source_at=VALUES(checked_source_at),fingerprint=VALUES(fingerprint),reasons_json=VALUES(reasons_json),evidence_json=VALUES(evidence_json),checked_at=NOW(),applied_at=COALESCE(VALUES(applied_at),applied_at)')
        ->execute([$ctx['order']['id'], $state, PA_POLICY_VERSION, $ctx['order']['row_version'], $ctx['source']['synced_at'] ?? null, $fingerprint, $reasons, $json, $applied ? date('Y-m-d H:i:s') : null]);
    if (!$old || $old['fingerprint'] !== $fingerprint) {
        ps_audit('order', $ctx['order']['id'], $applied ? 'auto_review_passed' : 'auto_review_check', ['type' => 'system', 'id' => 0, 'role' => 'finance'], ['policy_version' => PA_POLICY_VERSION, 'state' => $state, 'reasons' => $result['reasons'], 'evidence' => $evidence]);
    }
}

/** Dry checks have zero writes. Apply re-reads and locks all evidence, never overwrites financials. */
function pa_retryable_database_error(Throwable $e)
{
    return $e instanceof PDOException && ((string)$e->getCode() === '40001' || (int)($e->errorInfo[1] ?? 0) === 1213);
}

/**
 * 套餐已含空间 / 域名的网站订单（网站模板、AI网站定制）：订单已选好成本中心程序套餐、业务已完成、资源模式还停在“待技术确认”时，
 * 视同技术确认“无需另选域名 / 服务器”（与批量审核、导入时一致），自动确认资源并带入套餐成本，不再等人工。
 * 只在自动结算（apply）的事务里执行；有交付、套餐、未结算、未锁月、没有分成快照才动。返回是否确认了。
 */
function pa_auto_confirm_resource(array $ctx)
{
    $o = $ctx['order'];
    if (empty($ctx['catalog']['resources']) || in_array($o['settlement_status'], ['approved', 'locked'], true)) return false;
    if (($o['delivery_status'] ?? '') !== 'finished' || ($ctx['period_status'] ?? '') === 'locked' || (int)($ctx['snapshot_count'] ?? 0) > 0) return false;
    if ($ctx['resource'] && ($ctx['resource']['domain_mode'] ?? 'pending') !== 'pending') return false;
    $program = 0;
    foreach ($ctx['items'] ?? [] as $item) if (($item['category'] ?? '') === 'program' && !empty($item['template_id'])) { $program = (int)$item['template_id']; break; }
    // 加购 / 纯利润 / 补差价 / SSL 证书 / 加语言这类附加项本身没有域名和空间，不用等技术确认
    $addon = $program <= 0 && (preg_match('/加购|纯利润|补差价/u', (string)($o['order_kind'] ?? '')) || preg_match('/业务说明：[^；]*(ssl|证书|加语言|加中文|补差价|纯利润)/iu', (string)($o['note'] ?? '')));
    if ($program <= 0 && !$addon) return false;
    require_once __DIR__ . '/ProjectIntake.php';
    $actor = ['type' => 'system', 'id' => 0, 'role' => 'finance'];
    ps_intake_confirm_resources((int)$o['id'], 'none', 0, 0, $actor, $program);
    ps_audit('order', (int)$o['id'], 'confirm_resources', $actor, ['domain_mode' => 'none', 'via' => $addon ? 'auto_review_addon' : 'auto_review', 'program_template_id' => $program]);
    return true;
}

function pa_check_order($orderId, $apply = false, $persist = false)
{
    $outerTransaction = db()->inTransaction();
    for ($attempt = 0; $attempt < 3; $attempt++) {
        try { return pa_check_order_once($orderId, $apply, $persist); }
        catch (PDOException $e) {
            // A MySQL deadlock can invalidate the entire parent transaction: never replay it.
            if ($outerTransaction || $attempt === 2 || !pa_retryable_database_error($e)) throw $e;
            // Each isolated attempt rolled back completely; reload all financial facts.
            usleep(50000 * ($attempt + 1));
        }
    }
}

/** 免财务审核业务：把订单上不超过 PA_SPOT_COST_AUTO_LIMIT 的待审成本直接通过（记审计）。返回是否有成本被通过。 */
function pa_spot_approve_small_costs(array $ctx)
{
    // 资源尚未由技术确认前，商品明细生成的预估成本先保持待审，避免技术后续上传真实套餐时被误判为“原套餐成本已确认”
    if (($ctx['resource']['domain_mode'] ?? '') === 'pending') return false;
    $n = 0;
    foreach ($ctx['costs'] as $cost) {
        if (($cost['review_status'] ?? '') !== 'pending' || abs((float)$cost['amount']) > PA_SPOT_COST_AUTO_LIMIT) continue;
        $u = db()->prepare("UPDATE project_costs SET review_status='approved',review_note='免财务审核业务：小额成本自动通过，事后抽查' WHERE id=? AND review_status='pending'");
        $u->execute([(int)$cost['id']]);
        if ($u->rowCount()) { $n++; ps_audit('cost', (int)$cost['id'], 'auto_approve_spot', ['type' => 'system', 'id' => 0, 'role' => 'finance'], ['order_id' => (int)$ctx['order']['id'], 'amount' => (float)$cost['amount']]); }
    }
    return $n > 0;
}

function pa_check_order_once($orderId, $apply = false, $persist = false)
{
    // The rollout/pause switch also gates explicit automatic processing, not just cron.
    if ($apply && !ps_setting_get('auto_review_enabled', false)) { $apply = false; $persist = true; }
    $p = db(); $nested = $p->inTransaction(); $transaction = $apply || $persist;
    if ($transaction) { if ($nested) $p->exec('SAVEPOINT auto_review_order'); else $p->beginTransaction(); }
    try {
        $ctx = pa_context($orderId, $transaction);
        if ($apply && pa_auto_confirm_resource($ctx)) $ctx = pa_context($orderId, true);
        // 免财务审核业务：小额待审成本随自动结算一并通过（事后抽查）
        if ($apply && in_array(ps_business_normalize($ctx['order']['project_type'] ?? ''), PA_SPOT_CHECK_BUSINESSES, true) && pa_spot_approve_small_costs($ctx)) $ctx = pa_context($orderId, true);
        $result = pa_evaluate($ctx); $applied = false;
        if ($apply && $result['can_apply']) {
            $spot = !empty($result['spot_check']);
            if ($result['receipt_to_add_cents'] > 0) {
                $byPayment = $ctx['payment']['paid_cents'] === $result['receipt_to_add_cents'] && $ctx['payment']['references'];
                $isShippedPayment = $byPayment && !empty($ctx['payment']['references'][0]['status']) && preg_match('/已发货|等待买家确认|等待确认收货/u', $ctx['payment']['references'][0]['status']);
                $receiptNote = $spot ? '免财务审核业务：' . ($byPayment ? '按店铺实付' : '按售价') . '登记收款，待财务抽查' : ($isShippedPayment ? '系统核对店铺发货实付字段确认收款' : '系统核对店铺实付字段确认收款（非售价推算）');
                $p->prepare("INSERT INTO project_cash_movements (order_id,movement_type,amount,note,review_status,submitted_by_type,submitted_by_id,reviewed_at) VALUES (?,'receipt',?,?,'approved','system',0,NOW())")
                    ->execute([$orderId, $result['receipt_to_add_cents'] / 100, $receiptNote]);
                $cashId = (int)$p->lastInsertId();
                if ($byPayment) $p->prepare("INSERT INTO project_auto_cash_evidence (order_id,movement_type,cash_movement_id,source_order_id,source_key,amount,evidence_hash,created_at) VALUES (?,'receipt',?,?,?,?,?,NOW())")
                    ->execute([$orderId, $cashId, $ctx['payment']['references'][0]['source_order_id'], $ctx['payment']['references'][0]['source_key'], $result['receipt_to_add_cents'] / 100, hash('sha256', json_encode($ctx['payment']))]);
                ps_recalculate_cash($orderId);
            }
            // Original order month only; locked months never silently roll forward.
            ps_approve_order($orderId, ['type' => 'system', 'id' => 0, 'role' => 'finance'], pa_payroll_month_for($ctx['order']['order_date']));
            $ctx = pa_context($orderId, true); $result = pa_evaluate($ctx); $result['state'] = $spot ? 'spot_check' : 'auto_passed'; $applied = true;
        }
        if ($transaction) pa_record($ctx, $result, $applied);
        if ($transaction) { if ($nested) $p->exec('RELEASE SAVEPOINT auto_review_order'); else $p->commit(); }
        $result['order_id'] = (int)$orderId; $result['applied'] = $applied;
        return $result;
    } catch (Throwable $e) {
        if ($transaction && $p->inTransaction()) { if ($nested) $p->exec('ROLLBACK TO SAVEPOINT auto_review_order'); else $p->rollBack(); }
        throw $e;
    }
}

function pa_batch($limit = 200, $apply = false, $persist = false, $month = '', $financeUsername = '')
{
    $limit = max(1, min(10000, (int)$limit));
    $where = ''; $params = [];
    if ($month !== '') {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) throw new RuntimeException('月份无效');
        $where = " WHERE o.order_date>=? AND o.order_date<DATE_ADD(?,INTERVAL 1 MONTH)"; $params = [$month . '-01', $month . '-01'];
    }
    if ($financeUsername !== '' && $financeUsername !== 'all') $where .= ($where === '' ? ' WHERE ' : ' AND ') . ps_finance_business_condition($financeUsername);
    $join = pa_storage_available() ? ' LEFT JOIN project_auto_reviews a ON a.order_id=o.id' : '';
    $changedChildren = " OR EXISTS(SELECT 1 FROM project_participants p WHERE p.order_id=o.id AND p.created_at>a.checked_at) OR EXISTS(SELECT 1 FROM project_costs c WHERE c.order_id=o.id AND c.created_at>a.checked_at) OR EXISTS(SELECT 1 FROM project_cash_movements m WHERE m.order_id=o.id AND m.created_at>a.checked_at) OR EXISTS(SELECT 1 FROM project_audit_logs l WHERE l.entity_type='order' AND l.entity_id=o.id AND l.created_at>a.checked_at AND l.action NOT IN('auto_review_check','auto_review_passed'))";
    $sort = $join ? "CASE WHEN a.order_id IS NULL OR a.checked_row_version<>o.row_version OR a.policy_version<>'" . PA_POLICY_VERSION . "' OR NOT(a.checked_source_at<=>s.synced_at) OR o.updated_at>a.checked_at" . $changedChildren . " THEN 0 ELSE 1 END,a.checked_at ASC," : '';
    $q = db()->prepare('SELECT o.id FROM project_orders o LEFT JOIN project_order_sources s ON s.order_id=o.id' . $join . $where . ' ORDER BY ' . $sort . 'o.id ASC LIMIT ' . $limit);
    $q->execute($params); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    $out = ['policy_version' => PA_POLICY_VERSION, 'dry_run' => !$apply && !$persist, 'checked' => 0, 'applied' => 0, 'states' => [], 'reason_counts' => [], 'errors' => []];
    foreach ($ids as $id) {
        try {
            $r = pa_check_order((int)$id, $apply, $persist); $out['checked']++; $out['applied'] += $r['applied'] ? 1 : 0;
            $out['states'][$r['state']] = ($out['states'][$r['state']] ?? 0) + 1;
            foreach ($r['reasons'] as $reason) $out['reason_counts'][$reason['code']] = ($out['reason_counts'][$reason['code']] ?? 0) + 1;
        } catch (Throwable $e) {
            $message = $e instanceof PDOException ? '数据库核对失败；本单事务已回滚，详见服务器日志' : mb_substr($e->getMessage(), 0, 200);
            $out['errors'][] = ['order_id' => (int)$id, 'reason' => $message];
            if ($apply || $persist) {
                try { pa_record(pa_context((int)$id), ['state'=>'exception','reasons'=>[['code'=>'processing_failed','kind'=>'exception','text'=>$message]]]); }
                catch (Throwable $recordError) { error_log('auto_review_error_record order=' . (int)$id . ' ' . $recordError->getMessage()); }
            }
            error_log('auto_review order=' . (int)$id . ' ' . $e->getMessage());
        }
    }
    return $out;
}

function pa_view(array $row)
{
    $state = $row['auto_review_state'] ?? 'queued';
    $stale = isset($row['auto_review_version']) && ((int)$row['auto_review_version'] !== (int)$row['row_version'] || ($row['auto_review_policy'] ?? '') !== PA_POLICY_VERSION || ($row['auto_review_source_at'] ?? null) !== ($row['source_synced_at'] ?? null));
    if ($stale) $state = 'queued';
    if ($state === 'queued' && in_array($row['settlement_status'], ['approved', 'locked'], true)) $state = ($row['auto_review_state'] ?? '') === 'spot_check' ? 'spot_check' : 'settled';
    $reasons = $stale ? [] : (json_decode((string)($row['auto_review_reasons'] ?? ''), true) ?: []);
    $closed = in_array($row['settlement_status'] ?? '', ['approved', 'locked'], true);
    if ($closed) {
        // 财务已审核/锁定的订单：过滤掉事前提醒项（如“历史实收按售价估算，请财务复核”等），只保留事后异常（退款冲突、流水不平）
        $reasons = array_values(array_filter($reasons, function ($r) {
            return in_array($r['code'] ?? '', ['cash_ledger_mismatch', 'later_refund', 'external_refund_pending'], true);
        }));
        if (!$reasons) {
            $state = in_array($state, ['auto_passed', 'spot_check'], true) ? $state : 'settled';
        }
    }
    // 已存下来的旧提示文字换成大白话（不改核对规则版本，避免全部订单重新排队）
    $plainText = ['已匹配订单来源，但尚无明确实付字段或已核验收款；比例分成须等实收' => '已找到这张订单，但还没有这笔钱的收款记录；按比例算的提成要等收款确认后才能结算', '尚未匹配可信收款流水；售价仅用于预估' => '还没找到这笔钱的收款记录；现在显示的金额只是按售价估算的预计值', '没有可结算净实收，需核对收退款' => '还没有已确认的收款，暂时无法结算；请财务核对收款和退款'];
    foreach ($reasons as $ri => $reasonRow) if (isset($reasonRow['text'], $plainText[$reasonRow['text']])) $reasons[$ri]['text'] = $plainText[$reasonRow['text']];
    [$label, $tone] = pa_state_meta($state);
    $guidance = $state === 'wait_sync' ? '订单已经导入成功，不用重新上传。系统还没找到这笔钱的收款记录，所以暂时不能结算。请财务把对应的收款流水（微信 / 对公收款也一样）传到“店铺交易流水”，或在订单里手动登记收款；登记后系统会自动继续核对。' : ($state === 'wait_finance' ? '资料已提交，正在等待财务核验。这不是报单失败，无需重复提交；有待补凭证时请在结算单补充。' : ($state === 'spot_check' ? '这类订单不需要财务逐单审核，系统已自动结算并计入报酬；财务会事后抽查，发现问题再调整。' : ''));
    return ['state' => $state, 'label' => $label, 'tone' => $tone, 'reasons' => $reasons, 'guidance' => $guidance, 'checked_at' => $row['auto_review_checked_at'] ?? null];
}

/** Ancillary review never rolls back or blocks a successful upload/save. */
function pa_after_save(array $ids, $budgetSeconds = 15)
{
    if (!pa_storage_available()) return;
    $apply = (bool)ps_setting_get('auto_review_enabled', false);
    $deadline = microtime(true) + (float)$budgetSeconds; // 超出时间预算的订单留给定时核对，上传请求不能被拖到网关超时
    foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 500) as $id) {
        if (microtime(true) > $deadline) break;
        try { pa_check_order($id, $apply, true); }
        catch (Throwable $e) { error_log('auto_review_after_save order=' . $id . ' ' . $e->getMessage()); }
    }
}
