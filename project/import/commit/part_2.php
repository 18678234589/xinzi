<?php
            try {
                $draftFileId = (int)($_SESSION['project_import_file'] ?? 0);
                $draftRevision = $_SESSION['pse_import_revisions'][$draftFileId] ?? null;
                if ($draftRevision !== null) { $draftLock = $pdo->prepare('SELECT id FROM project_import_files WHERE id=? FOR UPDATE'); $draftLock->execute([$draftFileId]); }
                if ($draftRevision !== null && $draftRevision !== pse_revision($draftFileId, true)) throw new RuntimeException('表格在核对后又有修改，请重新核对再提交');
                $insertOrder = $pdo->prepare('INSERT INTO project_orders (order_no,customer_name,project_type,order_kind,shop,contract_amount,receipt_amount,order_date,delivery_status,note,created_by_admin) VALUES (?,?,?,?,?,?,0,?,?,?,?)'
    );
                $importedLines = [];
                $importedEntries = [];
                $rowCommitErrors = [];
                $previewIndexByLine = [];
                foreach ($preview as $pIdx => $pRow) $previewIndexByLine[(int)$pRow['line']] = $pIdx;
                foreach ($ready as $readyEntry) {
                    [$row, $domainTemplate, $serverTemplate, $programTemplate, $forcedMode] = $readyEntry;
                    $pdo->exec('SAVEPOINT import_row');
                    try {
                    if ($programTemplate && !empty($row['items'])) foreach ($row['items'] as &$item) if ($item['category'] === 'program') { $item['template_id'] = (int)$programTemplate
    ['id']; break; }
                    unset($item);
                    $existingQuery = $pdo->prepare('SELECT o.id,o.project_type,o.settlement_status,o.shop,o.contract_amount,s.payment_nickname,s.payment_reference,s.price_source FROM project_orders o LEFT JOIN project_order_sources s ON s.order_id=o.id WHERE o.order_no=? FOR UPDATE'
    );
                    $existingQuery->execute([$row['order_no']]);
                    $existing = $existingQuery->fetch();
                    if ($existing) {
                        if (!empty($row['writing']) && $row['writing']['source'] === 'editor' && !empty($row['join_parent'])) {
                            if ((int)$row['join_parent']['id'] !== (int)$existing['id'] || $existing['settlement_status'] !== 'draft') throw new RuntimeException('第 ' . $row['line'] . ' 行原订单已变化或已审核，请由财务核对新增编辑参与');
                            $orderId = (int)$existing['id'];
                            $editors = $actor['role'] === 'finance' ? array_keys($row['people']['technical']) : [(int)$actor['employee_id']];
                            foreach ($editors as $editorId) {
                                $sales = $pdo->prepare("SELECT 1 FROM project_participants WHERE order_id=? AND employee_id=? AND commission_group='customer_service'");
                                $sales->execute([$orderId, (int)$editorId]);
                                if ($sales->fetchColumn()) throw new RuntimeException('第 ' . $row['line'] . ' 行本人已是原单接单客服，不能再把同一单作为编辑对接重复领补助');
                                poj_join_group($orderId, (int)$editorId, 'technical', '对接编辑', $actor, ['line'=>$row['line'],'reason'=>'编辑对接只加入原单，不修改销售资料','source_file_id'=>$draftFileId]);
                            }
                            $pdo->exec('RELEASE SAVEPOINT import_row');
                            $imported++;
                            $importedLines[] = (int)$row['line'];
                            $importedEntries[] = $readyEntry;
                            continue; // 接单客服、收入、成本、昵称、日期、交付状态全部沿用原单。
                        }
                        if ((ps_business_normalize($existing['project_type']) !== ($row['project_type'] ?? $selectedBusiness) && (int)($row['join_parent']['id'] ?? 0) !== (int)$existing['id']) || in_array($existing['settlement_status'], ['approved'
    ,'locked'], true)) throw new RuntimeException('第 ' . $row['line'] . ' 行订单状态已变化，请重新预览');
                        if ($departmentMode && !ps_department_import_is_order((int)$existing['id']) && $actor['role'] !== 'finance') throw new RuntimeException('第 ' . $row['line'
    ] . ' 行同号订单不是网站售后部门订单');
                        $commitConflicts = ps_customer_intake_blocking(ps_customer_intake_conflicts($existing, $row));
                        $priceVerdict = null;
                        if (in_array('售价', $commitConflicts, true)) { // 与预览同一套店铺流水裁决（防止预览后数据变化）
                            $priceVerdict = poj_price_verdict(['id' => (int)$existing['id'], 'order_no' => $row['order_no'], 'contract_amount' => $existing['contract_amount'], 'price_source' => $existing['price_source']], $row['contract_amount'], $row['order_no'], $actor);
                            if (in_array($priceVerdict['verdict'], ['adopt_sheet', 'keep_system', 'owner_correct'], true)) $commitConflicts = ps_customer_intake_blocking(array_values(array_diff($commitConflicts, ['售价'])));
                            else $priceVerdict = null;
                        }
                        if (array_intersect($commitConflicts, $selectedBusiness === '商标' && $actor['role'] === 'technical' ? ['售价'] : ['店铺'
    , '售价', '付款昵称', '支付流水号'])) throw new RuntimeException('第 ' . $row['line'] . ' 行买家资料与原单不一致，请重新核对');
                        $orderId = (int)$existing['id'];
                        if (!empty($row['site_rebind_order_id']) && !empty($row['site_key'])) { // 把之前的自动标识（auto-N）或模板占位域名（example.com 等）更新成表格里的真实域名
                            $rebindDup = $pdo->prepare('SELECT 1 FROM project_site_projects WHERE external_order_no=? AND site_key=?'); $rebindDup->execute([(string)$row['site_external_no'], (string)$row['site_key']]);
                            $curSiteKeyQ = $pdo->prepare('SELECT site_key FROM project_site_projects WHERE order_id=?'); $curSiteKeyQ->execute([(int)$row['site_rebind_order_id']]); $curSiteKey = (string)$curSiteKeyQ->fetchColumn();
                            if (!$rebindDup->fetchColumn() && $curSiteKey !== '' && (strpos($curSiteKey, 'auto-') === 0 || psp_is_placeholder_key($curSiteKey))) {
                                $pdo->prepare('UPDATE project_site_projects SET site_key=? WHERE order_id=?')->execute([(string)$row['site_key'], (int)$row['site_rebind_order_id']]);
                                ps_audit('order', (int)$row['site_rebind_order_id'], 'site_identity_rebind', $actor, ['from' => $curSiteKey, 'site_key' => (string)$row['site_key']]);
                            }
                        }
                        if (!empty($row['site_bind_existing']) && !empty($row['site_key']) && !psp_order($orderId)) psp_register($orderId, $orderId, (string)$row['site_external_no'], (string)$row['site_key'], $actor);
                        if ($priceVerdict && in_array($priceVerdict['verdict'], ['adopt_sheet', 'owner_correct'], true) && poj_apply_price($orderId, $row['contract_amount'], $priceVerdict['flow'], $actor, ['line' => $row['line']] + ($priceVerdict['verdict'] === 'owner_correct' ? ['basis' => '上传人本人更正自己写错的售价（草稿、无收款、无流水）'] : []))) $existing['contract_amount'] = $row['contract_amount'];
                        // 同号二次上传只补缺失的分成组；已有技术或客服不改人、不改权重。
                        $missing = [];
                        foreach (['technical', 'customer_service'] as $groupKey) if ($row['people'][$groupKey] && !ps_import_group_taken($orderId, $groupKey)) $missing[$groupKey] =
    array_values($row['people'][$groupKey]);
                        if ($missing) { ps_intake_participants($orderId, $missing, $row['project_type'] ?? $selectedBusiness); ps_audit('order', $orderId, 'import_add_participants'
    , $actor, ['line' => $row['line'], 'groups' => array_keys($missing)]); }
                        // 财务重传表格更正参与人：表格里某组写了人且与现有不同，该组换成表格里的人（已审核 / 有分成快照的订单不动，记审计）
                        if ($actor['role'] === 'finance' && !$departmentMode) poj_replace_groups_from_sheet($orderId, $row['people'], $actor, $row['project_type'] ?? $selectedBusiness, $row['line']);
                        // 商标：技术组已有资料专员时，提交专员（或反之）上传同一单按岗位加入
                        if ($selectedBusiness === '商标' && !isset($missing['technical']) && $actor['role'] === 'technical' && isset($row['people']['technical'][(int)$actor['employee_id'
    ]])) {
                            $openRole = ps_trademark_technical_role_open($orderId, (int)$actor['employee_id'], $row['people']['technical'][(int)$actor['employee_id']]['role']);
                            if ($openRole !== null) { ps_trademark_add_technical($orderId, (int)$actor['employee_id'], $openRole); ps_audit('order', $orderId, 'import_add_participants'
    , $actor, ['line' => $row['line'], 'groups' => ['technical'], 'role' => $openRole]); }
                        }
                        // 商标：客服表标注的新客户 / 同客户 / 小额返款以客服为准，覆盖资料专员先建单时的“普通订单”
                        if ($selectedBusiness === '商标' && in_array($actor['role'], ['customer_service', 'finance'], true) && in_array($row['order_kind'] ?? '', ['新客户', '同客户'
    , '小额返款'], true)) {
                            $kindUpdate = $pdo->prepare("UPDATE project_orders SET order_kind=? WHERE id=? AND order_kind='普通订单'");
                            $kindUpdate->execute([$row['order_kind'], $orderId]);
                            if ($kindUpdate->rowCount()) ps_audit('order', $orderId, 'import_order_kind', $actor, ['line' => $row['line'], 'from' => '普通订单', 'to' => $row['order_kind'
    ]]);
                        }
                        // 共同接单：同一笔销售（跨业务金额相同）或同业务共同客服，本人加入原订单的分成组并重新均分该组权重
                        $alreadyIn = $pdo->prepare('SELECT 1 FROM project_participants WHERE order_id=? AND employee_id=? LIMIT 1');
                        $alreadyIn->execute([$orderId, (int)$actor['employee_id']]);
                        if (!empty($row['join_parent']) && !$alreadyIn->fetchColumn()) { // 上面补缺失分成组时已把本人记进空着的组，就不再重复加入
                            $joinTarget = !empty($row['writing']) && $row['writing']['source'] === 'editor'
                                ? ['group'=>'technical','role'=>'对接编辑']
                                : poj_join_target((int)$actor['employee_id'], $existing['project_type'], $orderId, $actor['role']);
                            poj_join_group($orderId, (int)$actor['employee_id'], $joinTarget['group'], $joinTarget['role'], $actor, ['line' => $row['line'], 'reason' => '同一笔销售只记一次', 'from_business' => $row['project_type']]);
                        } elseif (!empty($row['join_group']) && $row['join_group'] === 'backend') {
                            ps_import_add_backend($orderId, (int)$actor['employee_id'], $actor, ['line' => $row['line'], 'reason' => '导入：表格写本人为后端，订单只有前端']);
                        } elseif (!empty($row['join_group']) && in_array($row['join_group'], ['customer_service', 'technical'], true)) {
                            poj_join_group($orderId, (int)$actor['employee_id'], $row['join_group'], (string)($row['join_role'] ?? ($row['join_group'] === 'technical' ? '技术' : '客服')), $actor, ['line' => $row['line'], 'reason' => $row['join_group'] === 'technical' ? '上传人确认参与，作为共同技术加入' : '同一订单多位客服分摊']);
                        }
                        if ($actor['role'] !== 'finance' && !$departmentMode && !ps_management_can_business($actor, $selectedBusiness)) {
                            $access = $pdo->prepare('SELECT 1 FROM project_participants WHERE order_id=? AND employee_id=?');
                            $access->execute([$orderId, (int)$actor['employee_id']]);
                            if (!$access->fetchColumn()) throw new RuntimeException('第 ' . $row['line'] . ' 行本人尚未关联此订单');
                        }
                        if (in_array($actor['role'], ['customer_service','finance'], true)) {
                            $changed = ps_save_customer_intake($orderId, ['customer_name' => $row['payment_nickname'], 'shop' => $row['shop'], 'contract_amount' => $row['contract_amount'
    ], 'payment_nickname' => $row['payment_nickname'], 'payment_reference' => $row['payment_reference'] ?? ''], $actor, true, true);
                            if ($changed) ps_audit('order', $orderId, 'import_customer_intake', $actor, ['line' => $row['line'], 'fields' => $changed]);
                        }
                        // 重新上传覆盖：表格里写了且与系统不同的店铺 / 订单日期 / 付款昵称，以本次表格为准更新（未审核订单；售价、成本、件数另有规则）
                        poj_overwrite_basics($orderId, $row, $actor);
                        if ($row['details']) {
                            $q = $pdo->prepare('SELECT details_json FROM project_order_details WHERE order_id=? FOR UPDATE');
                            $q->execute([$orderId]);
                            $details = json_decode((string)($q->fetchColumn() ?: '{}'), true) ?: [];
                            $pricingDetailsBefore = $details;
                            if ($selectedBusiness === '商标') ptc_merge_import_details($orderId, $details, $row['details'], $actor);
                            $detailsChanged = $pricingDetailsBefore !== $details;
                            // 空的补上；已有且与表格不同的描述性字段（商标名称、办理事项 / 网报类型、小程序名称等）以本次表格为准覆盖；件数和计价字段另有规则
                            $overwritten = [];
                            foreach ($row['details'] as $key => $value) {
                                $value = trim((string)$value);
                                if ($value === '') continue;
                                $current = trim((string)($details[$key] ?? ''));
                                if ($current === '') { $details[$key] = $value; $detailsChanged = true; }
                                elseif ($current !== $value && !in_array($key, ['trademark_count', 'trademark_service', 'trademark_extra_count'], true)) { $details[$key] = $value; $detailsChanged = true; $overwritten[$key] = [$current, $value]; }
                            }
                            if ($overwritten) ps_audit('order', $orderId, 'import_overwrite_details', $actor, ['line' => $row['line'], 'changes' => $overwritten]);
                            // 商标资料 / 提交专员按件计：以专员表的“商标个数”为准（客服表“数量”可能不同）
                            $tmCount = (string)($row['details']['trademark_count'] ?? '');
                            if ($selectedBusiness === '商标' && $actor['role'] === 'technical' && is_numeric($tmCount) && (string)($details['trademark_count'] ?? '') !== $tmCount
    ) {
                                ps_audit('order', $orderId, 'import_trademark_count', $actor, ['line' => $row['line'], 'from' => $details['trademark_count'] ?? '', 'to' => $tmCount
    ]);
                                $details['trademark_count'] = $tmCount; $detailsChanged = true;
                            }
                            if ($detailsChanged) {
                                $pdo->prepare('INSERT INTO project_order_details (order_id,business_name,details_json) VALUES (?,?,?) ON DUPLICATE KEY UPDATE details_json=VALUES(details_json)'
    )
                                    ->execute([$orderId, $row['project_type'] ?? $selectedBusiness, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                            }
                        }
                        if ($resourceSelection) {
                            $resource = $pdo->prepare('SELECT domain_mode FROM project_order_resources WHERE order_id=? FOR UPDATE');
                            $resource->execute([$orderId]);
                            $mode = $resource->fetchColumn();
                            if ($forcedMode === 'pending') {
                                if ($mode === false) ps_intake_save_resources($orderId, 'excel', (int)$row['line'], null, null, is_numeric($row['ssl_used']) ? $row['ssl_used'] : null
    , 'pending');
                            } elseif ($mode === 'pending') {
                                ps_intake_confirm_resources($orderId, $domainTemplate ? 'template' : 'none', $domainTemplate['id'] ?? 0, $serverTemplate['id'] ?? 0, $actor, $programTemplate
    ['id'] ?? 0);
                            } elseif ($mode === false) {
                                ps_intake_save_resources($orderId, 'excel', (int)$row['line'], $domainTemplate, $serverTemplate, is_numeric($row['ssl_used']) ? $row['ssl_used'] : null
    , null, $programTemplate);
                                if ($programTemplate) ps_intake_add_template_cost($orderId, $programTemplate, $actor, 'Excel 补充第' . $row['line'] . '行：程序套餐');
                                if ($domainTemplate) ps_intake_add_template_cost($orderId, $domainTemplate, $actor, 'Excel 补充第' . $row['line'] . '行：域名');
                                if ($serverTemplate) ps_intake_add_template_cost($orderId, $serverTemplate, $actor, 'Excel 补充第' . $row['line'] . '行：服务器');
                            } elseif (!$row['resource_locked']) throw new RuntimeException('第 ' . $row['line'] . ' 行资源已被他人确认，请重新预览');
                        }
                        if (($row['payment_reference'] ?? '') !== '') $pdo->prepare("UPDATE project_order_sources SET payment_reference=? WHERE order_id=? AND payment_reference=''"
    )->execute([$row['payment_reference'], $orderId]);
                        if (($row['order_kind'] ?? '') !== '') {
                            // 部门代录：表格拍建站列明确给出类型的行（或上传人在预览中改选的），补充时按表格更正原单类型；仅补空值的行不变。
                            if ($departmentMode && (!empty($row['kind_mapped']) || $pickedKind !== '')) $pdo->prepare('UPDATE project_orders SET order_kind=? WHERE id=? AND order_kind<>?'
    )->execute([$row['order_kind'], $orderId, $row['order_kind']]);
                            else $pdo->prepare("UPDATE project_orders SET order_kind=? WHERE id=? AND order_kind=''")->execute([$row['order_kind'], $orderId]);
                        }
                        if (!empty($row['renewal_extras'])) $pdo->prepare("UPDATE project_orders SET note=CONCAT_WS('；', NULLIF(note,''), ?) WHERE id=?")->execute([implode('；',
    $row['renewal_extras']), $orderId]);
                        if (empty($row['join_parent'])) poi_save($orderId, $row['items'] ?? [], (int)$_SESSION['project_import_file'], $actor);
                        // 商标：补充上传（如资料专员的表补上商标个数）后也要把成本补齐 / 取较大者，不能只有先建单的那一份有成本
                        if (ps_business_normalize($existing['project_type']) === '商标') ptc_sync_order_cost($orderId, $actor, 'Excel 第' . $row['line'] . '行补充', $row['direct_cost'] ?? '');
                        // 森动备案：原单还没有成本时按表格“成本”补录（之前没带成本列上传的订单，重传带成本的表即可补上）
                        if (($row['project_type'] ?? $selectedBusiness) === '森动备案' && ps_business_normalize($existing['project_type']) === '森动备案') pfc_supplement_cost($orderId, $row, $actor);
                        // 状态只前进：原单未完成而本次表格写已完成 / 到账，更新为已完成（已审核 / 锁定的订单不动）
                        if (($row['delivery_status'] ?? '') === 'finished') {
                            $finish = $pdo->prepare("UPDATE project_orders SET delivery_status='finished',row_version=row_version+1 WHERE id=? AND delivery_status<>'finished' AND settlement_status NOT IN ('approved','locked')");
                            $finish->execute([$orderId]);
                            if ($finish->rowCount()) ps_audit('order', $orderId, 'import_delivery_finished', $actor, ['line' => $row['line'], 'from' => 'unfinished', 'to' => 'finished']);
                        }
                        if (!empty($row['delivery_downgrade'])) {
                            $down = $pdo->prepare("UPDATE project_orders SET delivery_status='unfinished',row_version=row_version+1 WHERE id=? AND delivery_status='finished' AND settlement_status NOT IN ('approved','locked')");
                            $down->execute([$orderId]);
                            if ($down->rowCount()) ps_audit('order', $orderId, 'import_delivery_unfinished', $actor, ['line' => $row['line'], 'from' => 'finished', 'to' => 'unfinished']);
                        }
                        if (!empty($row['template_dev'])) { require_once __DIR__ . '/../../../includes/ProjectTemplateDev.php'; ptmd_import_row($orderId, $row['template_dev'], $actor); }
                        ps_audit('order', $orderId, 'import_supplement', $actor, ['line' => $row['line'], 'order_no' => $row['order_no']]);
                        osr_save($orderId, $draftFileId, $row['source_rows'] ?? []);
                        if ($departmentMode) ps_department_import_record($orderId, $actor);
                        if (empty($row['multi_site_parent_no']) && empty($row['split_parent_id'])) {
                            foreach (($row['extra_order_nos'] ?? []) as $extraNo) pop_add($orderId, $extraNo, null, $actor, '上传表格订单编号格');
                        }
                        $pdo->exec('RELEASE SAVEPOINT import_row');
                        $imported++;
                        $importedLines[] = (int)$row['line'];
                        $importedEntries[] = $readyEntry;
                        continue;
                    }
                    if (!empty($row['existing_order_id'])) throw new RuntimeException('第 ' . $row['line'] . ' 行原订单已变化，请重新预览');
                    $noteParts = [];
                    if (!empty($row['split_parent'])) $noteParts[] = '分单：原单 ' . $row['split_parent']['project_type'] . ' ¥' . number_format((float)$row['split_parent']['contract_amount'], 2, '.', '') . '（' . ($row['split_parent_no'] ?? '') . '），本单 ' . $row['project_type'] . ' ¥' . ($row['contract_amount'] === '' ? '待补' : $row['contract_amount']) . (($row['contract_amount'] !== '' && abs((float)$row['contract_amount'] - (float)$row['split_parent']['contract_amount']) < 0.005) ? '（与原单金额相同：若是同一笔订单被两个业务各录一次，请财务确认是否都计提成）' : '');
                    if ($row['payment_nickname'] !== '') $noteParts[] = '付款昵称：' . $row['payment_nickname'];
                    if (($row['business_text'] ?? '') !== '') $noteParts[] = '业务说明：' . $row['business_text'];
                    if ($row['contact_note'] !== '') $noteParts[] = '客户联系方式：' . $row['contact_note'];
                    if ($programTemplate) $noteParts[] = '程序套餐：' . $programTemplate['name'] . ' ' . $programTemplate['specification'];
                    elseif ($businessDefinition['resources'] && $forcedMode !== 'pending' && $actor['role'] !== 'customer_service') $noteParts[] = $domainTemplate ? '域名：' . $domainTemplate
    ['name'] . ' ' . $domainTemplate['specification'] : '域名：无需域名';
                    if (count($row['lines'] ?? []) > 1) $noteParts[] = '合并表格第 ' . implode('、', $row['lines']) . ' 行';
                    if ($row['resource_note'] !== '') $noteParts[] = '域名/空间说明：' . $row['resource_note'];
                    foreach ($row['renewal_extras'] ?? [] as $renewalExtra) $noteParts[] = $renewalExtra;
                    if (is_numeric($row['ssl_used']) && (float)$row['ssl_used'] > 0) $noteParts[] = 'SSL 实际成本报备：¥' . $row['ssl_used'] . '（待技术补充成本凭证）'
    ;
                    $insertOrder->execute([$row['order_no'], $row['payment_nickname'], $row['project_type'], $row['order_kind'] ?? '', $row['shop'], $row['contract_amount'] === ''
    ? 0 : $row['contract_amount'], $row['order_date'], $row['delivery_status'], implode('；', $noteParts), $actor['role'] === 'finance' ? $actor['id'] : null]);
                    $orderId = (int)$pdo->lastInsertId();
                    if (!empty($row['multi_site_parent_no'])) {
                        $siteParent = $pdo->prepare('SELECT id FROM project_orders WHERE order_no=?');
                        $siteParent->execute([(string)$row['multi_site_parent_no']]);
                        if (($siteParentId = (int)$siteParent->fetchColumn()) && $siteParentId !== $orderId) pos_link($siteParentId, $orderId, $actor);
                    }
                    if (!empty($row['site_key'])) {
                        $rootId = !empty($row['multi_site_parent_no']) ? (int)($siteParentId ?? 0) : $orderId;
                        if (!$rootId) throw new RuntimeException('同一付款号的原网站项目尚未建单，请重新预览');
                        psp_register($orderId, $rootId, (string)$row['site_external_no'], (string)$row['site_key'], $actor);
                    }
                    if (!empty($row['split_parent_id'])) {
                        $parentCheck = $pdo->prepare('SELECT id FROM project_orders WHERE id=? AND order_no=?');
                        $parentCheck->execute([(int)$row['split_parent_id'], (string)$row['split_parent_no']]);
                        if (!$parentCheck->fetchColumn()) throw new RuntimeException('第 ' . $row['line'] . ' 行同号原订单已变化，请重新预览');
                        pos_link((int)$row['split_parent_id'], $orderId, $actor);
                        ps_audit('order', (int)$row['split_parent_id'], 'split_child_added', $actor, ['child_order_id' => $orderId, 'business' => $row['project_type'], 'amount' =>
    $row['contract_amount']]);
                    }
                    if (count($row['lines'] ?? []) > 1 && !empty($actor['employee_id'])) { try { require_once (dirname((dirname(__DIR__, 1)), 1)) . '/../includes/dup_feedback.php';
    pd_ask($orderId, $row['order_no'], (int)$actor['employee_id'], $row['lines'], $row['contract_amount']); } catch (Throwable $e) { /* 通知失败不影响导入 */ } }
                    $priceSource = ($row['contract_amount'] === '' && !($selectedBusiness === '森动备案' && ($row['order_kind'] ?? '') === '二次备案')) ? 'missing' : 'manual';
                    ps_source_record($orderId, $priceSource, $row['payment_nickname'], $row['trade_status'] ?? '', $row['payment_reference'] ?? '');
                    $writeBusiness = $row['project_type'] ?? $selectedBusiness;
                    $newDetails = $actor['role'] === 'customer_service' && $writeBusiness === '网站模板' ? ps_business_details($writeBusiness, []) : $row['details'];
                    // 客服建网站模板单时技术资料留空待技术填写，但“空间来源”“续费金额”“续费邮箱”是客服最清楚的（客户用自己的空间还是我们的、续费多少、怎么联系），照写
                    foreach (['space_source', 'renew_amount', 'renew_email'] as $csKey) if (($row['details'][$csKey] ?? '') !== '' && array_key_exists($csKey, $newDetails)) $newDetails[$csKey] = $row['details'][$csKey];
                    ps_save_business_details($orderId, $writeBusiness, $newDetails);
                    ps_intake_participants($orderId, $row['people'], $writeBusiness);
                    if ($departmentMode) ps_department_import_record($orderId, $actor);
                    if ($businessDefinition['resources']) ps_intake_save_resources($orderId, 'excel', (int)$row['line'], $domainTemplate, $serverTemplate, is_numeric($row['ssl_used'
    ]) ? $row['ssl_used'] : null, $actor['role'] === 'customer_service' || $forcedMode === 'pending' ? 'pending' : null, $programTemplate);
                    if (!empty($row['outsource'])) { $osTpl = ps_intake_template((int)$row['outsource']['template_id'], 'outsourcing'); if ($osTpl) ps_intake_add_template_cost($orderId, $osTpl, $actor, 'Excel 第' . $row['line'] . '行：外包技术', ps_outsource_is_actual($osTpl) ? (float)$row['outsource']['amount'] : 1); }
                    if ($programTemplate) ps_intake_add_template_cost($orderId, $programTemplate, $actor, 'Excel 第' . $row['line'] . '行：程序套餐');
                    if ($domainTemplate) ps_intake_add_template_cost($orderId, $domainTemplate, $actor, 'Excel 第' . $row['line'] . '行：域名');
                    if ($serverTemplate) ps_intake_add_template_cost($orderId, $serverTemplate, $actor, 'Excel 第' . $row['line'] . '行：服务器');
                    poi_save($orderId, $row['items'] ?? [], (int)$_SESSION['project_import_file'], $actor);
                    if (!empty($row['template_dev'])) { require_once __DIR__ . '/../../../includes/ProjectTemplateDev.php'; ptmd_import_row($orderId, $row['template_dev'], $actor); }
                    if ($businessDefinition['resources']) ps_intake_ssl_standard_cost($orderId, $row['ssl_used'] ?? null, $actor, 'Excel 第' . $row['line'] . '行：SSL 报备与标准成本一致');
                    // 商标成本按明确办理事项同步；实际成本差额、成品/国际/法务成本须财务审核。
                    if ($writeBusiness === '商标') ptc_sync_order_cost($orderId, $actor, 'Excel 第' . $row['line'] . '行', $row['direct_cost'] ?? '', implode(' ', [$row['details']['trademark_name'] ?? '', $row['details']['service_type'] ?? '', $row['contact_note'] ?? '', $row
    ['business_text'] ?? '', $row['resource_note'] ?? '']));
                    elseif (($row['direct_cost'] ?? '') !== '' && (float)$row['direct_cost'] != 0) {
                        // 部门结算表的稿费 / 杂志社费用：¥500 以内自动通过，超过的由财务审核（与成本中心模板阈值一致）。
                        $costAmount = round((float)$row['direct_cost'], 2);
                        $costStatus = abs($costAmount) <= 500 ? 'approved' : 'pending';
                        $costItemName = $businessDefinition['cost_label'] ?? ($selectedBusiness === '期刊' ? '杂志社 / 写手费用' : '写手稿费');
                        $pdo->prepare("INSERT INTO project_costs (order_id,category,item_name,quantity,unit,unit_price,amount,cost_kind,is_custom,reason,review_status,submitted_by_employee) VALUES (?,'outsourcing',?,1,'项',?,?,'one_time',1,?,?,?)"
    )
                            ->execute([$orderId, $costItemName, $costAmount, $costAmount, 'Excel 第' . $row['line'] . '行导入', $costStatus, $actor['employee_id'] ?? null]);
                    }
                    if ($writeBusiness === '森动备案' && ($row['direct_cost'] ?? '') === '') pfc_apply($orderId, $row['order_kind'] ?? '', $actor, 'Excel 第' . $row['line'] . '行');
                    if (empty($row['multi_site_parent_no']) && empty($row['split_parent_id'])) {
                        foreach (($row['extra_order_nos'] ?? []) as $extraNo) pop_add($orderId, $extraNo, null, $actor, '上传表格订单编号格');
                    }
                    ps_audit('order', $orderId, 'import', $actor, ['line' => $row['line'], 'order_no' => $row['order_no'], 'domain_template_id' => $domainTemplate['id'] ?? null]);
                    osr_save($orderId, $draftFileId, $row['source_rows'] ?? []);
                    $pdo->exec('RELEASE SAVEPOINT import_row');
                    $imported++;
                    $importedLines[] = (int)$row['line'];
                    $importedEntries[] = $readyEntry;
                    } catch (RuntimeException $rowEx) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT import_row');
                        $pdo->exec('RELEASE SAVEPOINT import_row');
                        $rowMsg = $rowEx->getMessage();
                        $rowCommitErrors[] = '第 ' . ((int)$row['line'] % 10000) . ' 行（' . $row['order_no'] . '）：' . $rowMsg;
                        if (isset($previewIndexByLine[(int)$row['line']])) {
                            $pi = $previewIndexByLine[(int)$row['line']];
                            $preview[$pi]['base_valid'] = false;
                            $preview[$pi]['status'] = '需处理';
                            $preview[$pi]['error'] = $rowMsg;
                        }
                    }
                }
                if ($imported === 0 && $rowCommitErrors) {
                    throw new RuntimeException(implode('；', array_slice($rowCommitErrors, 0, 5)));
                }
                if ($actor['role'] !== 'finance') {
                    $kindCounts = [];
                    foreach ($importedEntries as [$row]) if (!empty($row['layout_signature']) && !empty($row['order_kind'])) $kindCounts[$row['layout_signature']][$row['order_kind']] = ($kindCounts
    [$row['layout_signature']][$row['order_kind']] ?? 0) + 1;
                    foreach ($kindCounts as $signature => $counts) {
                        arsort($counts);
                        ps_import_kind_preference_save((int)$actor['employee_id'], $selectedBusiness, $signature, (string)array_key_first($counts));
                    }
                }
                $resultFileId = (int)$_SESSION['project_import_file'];
                $importReport = ps_import_result_save($resultFileId, $preview, $importedLines, $actor, $operator, $imported);
                if ($nested) $pdo->exec('RELEASE SAVEPOINT project_order_import');
                else $pdo->commit();
                // Import remains successful even when financial evidence needs supplementation.
                require_once (dirname((dirname(__DIR__, 1)), 1)) . '/../includes/ProjectAutoReview.php';
                try {
                    $reviewIds = [];
                    foreach ($importedEntries as $reviewEntry) {
                        if (!empty($reviewEntry[0]['writing']) && $reviewEntry[0]['writing']['source'] === 'editor' && !empty($reviewEntry[0]['join_parent'])) continue;
                        $reviewLookup = $pdo->prepare('SELECT id FROM project_orders WHERE order_no=?');
                        $reviewLookup->execute([$reviewEntry[0]['order_no']]);
                        if ($reviewId = (int)$reviewLookup->fetchColumn()) $reviewIds[] = $reviewId;
                    }
                    // 导入后自动把同订单号的店铺流水（付款昵称 / 交易状态 / 店铺）补进来：流水先上传、订单后导入，也不用再手动补
                    require_once (dirname((dirname(__DIR__, 1)), 1)) . '/../includes/ProjectOrderSource.php';
                    foreach ($reviewIds as $syncId) {
                        $syncNested = false;
                        try {
                            $syncRow = $pdo->prepare('SELECT order_no,shop FROM project_orders WHERE id=?'); $syncRow->execute([$syncId]); $syncOrder = $syncRow->fetch();
                            if ($syncOrder && substr((string)$syncOrder['order_no'], 0, 3) !== 'WX-') {
                                $syncNested = $pdo->inTransaction();
                                if ($syncNested) $pdo->exec('SAVEPOINT shop_sync_after_import'); else $pdo->beginTransaction();
                                ps_sync_existing_shop_order($syncId, $syncOrder['order_no'], (string)$syncOrder['shop']);
                                if ($syncNested) $pdo->exec('RELEASE SAVEPOINT shop_sync_after_import'); else $pdo->commit();
                            }
                        } catch (Throwable $syncError) { if ($pdo->inTransaction()) { if ($syncNested) $pdo->exec('ROLLBACK TO SAVEPOINT shop_sync_after_import'); else $pdo->rollBack(); } error_log('shop_statement_sync_after_import: ' . $syncError->getMessage()); }
                    }
                    pa_after_save($reviewIds);
                } catch (Throwable $reviewError) { error_log('auto_review_import_followup: ' . $reviewError->getMessage()); }
                // Ancillary renewal data cannot roll back or block valid financial orders.
                require_once (dirname((dirname(__DIR__, 1)), 1)) . '/../includes/ProjectRenewalImport.php';
                // 续费资料只在确有可补的行时才预置（pr_seed 要扫全部订单，备案等表没有续费列，不必每次导入都跑）
                if (pr_ready() && array_filter($importedEntries, function ($renewalEntry) { $f = $renewalEntry[0]['renewal_fields'] ?? []; return !empty($f) && (($f['phone'] ?? '') !== '' ||
    !empty($f['resources'])); })) {
                    try {
                        pr_seed();
                        foreach ($importedEntries as $renewalEntry) {
                            $renewalRow=$renewalEntry[0];
                            if (empty($renewalRow['renewal_fields'])) continue;
                            $renewalLookup=$pdo->prepare('SELECT id FROM project_orders WHERE order_no=?');
                            $renewalLookup->execute([$renewalRow['order_no']]); $renewalId=(int)$renewalLookup->fetchColumn();
                            if ($renewalId) pr_import_apply($renewalId,$renewalRow['renewal_fields'],$actor);
                        }
                    } catch (Throwable $renewalError) { error_log('renewal_import_followup: '.get_class($renewalError)); }
                }
                ps_ai_mark_applied($_SESSION['project_import_ai_touched'] ?? []);
                $preferenceEmployeeId = (int)($actor['employee_id'] ?? 0);
                if (!$preferenceEmployeeId && !empty($_SESSION['project_import_file'])) {
                    $ownerQuery = db()->prepare('SELECT employee_id FROM project_import_files WHERE id=?');
                    $ownerQuery->execute([(int)$_SESSION['project_import_file']]);
                    $preferenceEmployeeId = (int)$ownerQuery->fetchColumn();
                }
                if ($preferenceEmployeeId) {
                    $businessSignatures = array_unique(array_filter(array_map(function ($item) { return $item[0]['business_signature'] ?? ''; }, $importedEntries)));
                    foreach ($businessSignatures as $signature) ps_import_business_preference_save($preferenceEmployeeId, $signature, $selectedBusiness);
                }
                $remaining = array_values(array_filter($preview, function ($row) use ($importedLines) { return !in_array((int)$row['line'], $importedLines, true) && !in_array($row[
    'status'] ?? '', ['已导入过', '他人订单'], true); }));
                // 缺订单号 / 日期的真实订单：记为待补全，站内信 + 弹窗请上传人直接补填（弹窗补填后仍未通过的也继续保留）
                if (!empty($_SESSION['project_import_file'])) ps_import_followup_save((int)$_SESSION['project_import_file'], $actor, $selectedBusiness, $scope, array_keys(array_filter
    ($_SESSION['project_import_sheets'] ?? [], function ($i) { return !empty($i['used']); })), ps_import_followup_rows($remaining, $action === 'followup'));
                if (!empty($_SESSION['project_import_file'])) ps_import_issues_save((int)$_SESSION['project_import_file'], $remaining, 'commit');
                if (!empty($_SESSION['project_import_file'])) {
                    ps_import_file_mark((int)$_SESSION['project_import_file'], 'imported', ['imported_count' => count($importReport['written_order_ids']), 'skipped_count' => $importReport
    ['existing'] + $importReport['ignored'] + $importReport['pending'] + $importReport['conflict']]);
                }
                if ($remaining) {
                    $_SESSION['project_import_preview'] = $remaining;
                    $_SESSION['project_import_pending_lines'] = array_map(function ($row) { return (int)$row['line']; }, $remaining);
                    $preview = $remaining;
                } else {
                    unset($_SESSION['project_import_preview'], $_SESSION['project_import_actor'], $_SESSION['project_import_business'], $_SESSION['project_import_scope'], $_SESSION
    ['project_import_people'], $_SESSION['project_import_rule_month'], $_SESSION['project_import_file'], $_SESSION['project_import_sheets'], $_SESSION['project_import_ai_touched'],
    $_SESSION['project_import_pending_lines']);
                    $preview = [];
                }
            } catch (Throwable $e) { if ($nested) $pdo->exec('ROLLBACK TO SAVEPOINT project_order_import'); else $pdo->rollBack(); throw $e; }
