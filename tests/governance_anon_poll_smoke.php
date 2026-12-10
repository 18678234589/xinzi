<?php
// 匿名投票：一人一票、不能改票、投票人表与选票表没有可对应的字段、全部投完自动结束并公布票数。只允许本地隔离库。
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('BASE_URL', '');
require_once __DIR__ . '/../includes/ProjectGovernance.php';
require_once __DIR__ . '/../includes/governance/anon_poll.php';
require_once __DIR__ . '/require_isolated_database.php';
$pdo = db(); require_isolated_test_database($pdo);
if (DB_HOST !== '127.0.0.1' || (string)DB_PORT !== '13399') throw new RuntimeException('只允许本地隔离库');
$check = function ($ok, $label) { if (!$ok) throw new RuntimeException('未通过：' . $label); echo "  [OK] $label\n"; };
$throws = function (callable $f) { try { $f(); } catch (RuntimeException $e) { return $e->getMessage(); } return null; };
pgp_ensure();
$ids = $pdo->query("SELECT employee_id FROM project_governance_members WHERE governance_role='committee' AND is_active=1 ORDER BY employee_id")->fetchAll(PDO::FETCH_COLUMN);
$check(count($ids) >= 2, '有监委会成员：' . count($ids));
$a = ['type' => 'employee', 'id' => 1, 'employee_id' => (int)$ids[0]];
$check($throws(function () use ($a) { pgp_create($a, '', ['x', 'y']); }) !== null, '没有标题不能发起');
$check($throws(function () use ($a) { pgp_create($a, 't', ['x']); }) !== null, '少于 2 个选项不能发起');
$pid = pgp_create($a, '测试投票 ' . bin2hex(random_bytes(3)), ['甲', '乙', '丙', '乙']);
$p = pgp_list($ids[0])[0]; $check($p['options'] === ['甲', '乙', '丙'], '选项去重');
$check($throws(function () use ($a, $pid) { pgp_vote($a, $pid, 9); }) !== null, '无效选项被拒');
$k = 0;
foreach ($ids as $i => $eid) {
    $actor = ['type' => 'employee', 'id' => 1, 'employee_id' => (int)$eid];
    $opt = $i === 0 ? 1 : 0; pgp_vote($actor, $pid, $opt); $k++;
    if ($i === 0) { $check($throws(function () use ($actor, $pid) { pgp_vote($actor, $pid, 2); }) !== null, '同一人不能再投或改票'); $mid = pgp_list($eid)[0]; $check($mid['counts'] === null && $mid['status'] === 'open' && $mid['mine_voted'], '没投完前不公布票数，本人显示已投'); }
}
$res = pgp_list($ids[0])[0];
$check($res['status'] === 'closed' && $res['voted'] === count($ids), '全部投完自动结束');
$check($res['counts'][1] === 1 && $res['counts'][0] === count($ids) - 1 && $res['counts'][2] === 0, '票数正确');
$cols = array_merge($pdo->query('SHOW COLUMNS FROM project_governance_poll_voters')->fetchAll(PDO::FETCH_COLUMN), $pdo->query('SHOW COLUMNS FROM project_governance_poll_ballots')->fetchAll(PDO::FETCH_COLUMN));
$check(!array_intersect(['employee_id', 'voter_employee_id', 'created_at', 'voted_at'], $cols) && !in_array('option_idx', $pdo->query('SHOW COLUMNS FROM project_governance_poll_voters')->fetchAll(PDO::FETCH_COLUMN), true), '两张表没有人 / 时间 / 选项互相对应的字段');
$check($throws(function () use ($a, $pid) { pgp_vote($a, $pid, 0); }) !== null, '结束后不能再投');
$pid2 = pgp_create($a, '提前结束测试', ['甲', '乙']); $b = ['type' => 'employee', 'id' => 1, 'employee_id' => (int)$ids[1]];
$check($throws(function () use ($b, $pid2) { pgp_close($b, $pid2); }) !== null, '非发起人不能提前结束');
pgp_close($a, $pid2); $check(pgp_list($ids[0])[0]['status'] === 'closed', '发起人可提前结束');
echo "governance_anon_poll_smoke 通过\n";
