<?php
// “*”（全部部门）只在本人是当值轮值董事长期间生效：任期内展开，任期外自动去掉，其他部门条目保留。只允许本地隔离库（会写数据）。
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('BASE_URL', '');
require_once __DIR__ . '/../includes/ProjectGovernance.php';
require_once __DIR__ . '/require_isolated_database.php';
$pdo = db(); require_isolated_test_database($pdo);
if (DB_HOST !== '127.0.0.1' || (string)DB_PORT !== '13399') throw new RuntimeException('只允许本地隔离库');
$check = function ($ok, $label) { if (!$ok) throw new RuntimeException('未通过：' . $label); echo "  [OK] $label\n"; };
$pdo->exec("DELETE FROM project_governance_rotations WHERE note='SCOPE-TEST'");
$eid = (int)$pdo->query("SELECT employee_id FROM project_governance_members WHERE governance_role='chair' LIMIT 1")->fetchColumn();
$ins = $pdo->prepare("INSERT INTO project_governance_rotations (chair_employee_id,start_date,end_date,note) VALUES (?,?,?,'SCOPE-TEST')");
$today = date('Y-m-d');
$check(pg_scope_while_chair($eid, ['A部']) === ['A部'], '没有“*”时原样返回');
$ins->execute([$eid, date('Y-m-d', strtotime('+3000 days')), date('Y-m-d', strtotime('+3090 days'))]);
$active = pg_active_rotation(); $mine = $active && (int)$active['chair_employee_id'] === $eid;
if (!$mine) { $check(pg_scope_while_chair($eid, ['A部', '*']) === ['A部'], '不在任期内：去掉“*”，保留其他部门'); }
$pdo->exec("DELETE FROM project_governance_rotations WHERE note='SCOPE-TEST'");
$ins->execute([$eid, date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('+30 days'))]);
$active = pg_active_rotation();
if ($active && (int)$active['chair_employee_id'] === $eid) $check(pg_scope_while_chair($eid, ['A部', '*']) === ['A部', '*'], '任期内：保留“*”（全部部门）');
$other = $eid + 99999; $check(pg_scope_while_chair($other, ['A部', '*']) === ['A部'], '别人（不是当值董事长）：去掉“*”');
$pdo->exec("DELETE FROM project_governance_rotations WHERE note='SCOPE-TEST'");
$ins->execute([$eid, date('Y-m-d', strtotime('-100 days')), date('Y-m-d', strtotime('-10 days'))]);
$check(pg_scope_while_chair($eid, ['A部', '*']) === ['A部'], '任期已满：自动去掉“*”');
$pdo->exec("DELETE FROM project_governance_rotations WHERE note='SCOPE-TEST'");
echo "governance_chair_scope_smoke 通过\n";
